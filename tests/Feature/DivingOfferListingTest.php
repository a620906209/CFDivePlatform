<?php

namespace Tests\Feature;

use App\Models\DivingOffer;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\OfferListCache;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * 課程列表 API 的輸入處理（spec: diving-offers-api「課程列表 API」）。
 *
 * per_page=-1 曾讓查詢失去 LIMIT 而回傳全部資料；
 * q／region／tag 傳陣列或超長字串曾沒有任何驗證。
 */
class DivingOfferListingTest extends TestCase
{
    use RefreshDatabase;

    private ?User $provider = null;

    private function createOffers(int $count, array $attrs = []): void
    {
        $this->provider ??= User::factory()->create(['role' => 'provider']);
        ProviderProfile::firstOrCreate(
            ['user_id' => $this->provider->id],
            ['verification_status' => 'approved']
        );

        for ($i = 1; $i <= $count; $i++) {
            DivingOffer::create(array_merge([
                'provider_id' => $this->provider->id,
                'title' => "Course {$i}",
                'location' => 'Kenting',
                'spot' => 'Test Spot',
                'price' => 3000,
                'region' => '南部',
                'rating' => 0,
                'reviews' => 0,
            ], $attrs));
        }
    }

    private function countOfferQueriesWhile(callable $action): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();

        return collect(DB::getQueryLog())
            ->filter(fn ($query) => stripos($query['query'], 'diving_offers') !== false)
            ->count();
    }

    // ── 既有行為的回歸保護 ───────────────────────────────────

    public function test_index_defaults_to_12_per_page_and_includes_provider_id(): void
    {
        $this->createOffers(13);

        $response = $this->getJson('/api/diving-offers')->assertOk();

        $this->assertCount(12, $response->json('data'));
        $this->assertSame(12, $response->json('meta.per_page'));
        $this->assertSame(13, $response->json('meta.total'));
        $this->assertSame($this->provider->id, $response->json('data.0.provider_id'));
    }

    public function test_index_q_searches_title_and_location(): void
    {
        $this->createOffers(1, ['title' => '墾丁浮潛', 'location' => '屏東']);
        $this->createOffers(1, ['title' => 'Other', 'location' => '墾丁海邊']);
        $this->createOffers(1, ['title' => 'Unrelated', 'location' => '龍洞']);

        $response = $this->getJson('/api/diving-offers?q='.urlencode('墾丁'))->assertOk();

        $titles = array_column($response->json('data'), 'title');
        sort($titles);
        $this->assertSame(['Other', '墾丁浮潛'], $titles);
    }

    public function test_index_region_filters_by_exact_match(): void
    {
        $this->createOffers(1, ['title' => 'South', 'region' => '南部']);
        $this->createOffers(1, ['title' => 'SouthEast', 'region' => '南部外島']);

        $response = $this->getJson('/api/diving-offers?region='.urlencode('南部'))->assertOk();

        $this->assertSame(['South'], array_column($response->json('data'), 'title'));
    }

    public function test_index_tag_filters_by_partial_match(): void
    {
        $this->createOffers(1, ['title' => 'Beginner', 'tag' => '初學者,OWD']);
        $this->createOffers(1, ['title' => 'Advanced', 'tag' => '進階']);

        $response = $this->getJson('/api/diving-offers?tag='.urlencode('初學者'))->assertOk();

        $this->assertSame(['Beginner'], array_column($response->json('data'), 'title'));
    }

    public function test_index_page_and_per_page_select_the_requested_slice(): void
    {
        $this->createOffers(13);

        $response = $this->getJson('/api/diving-offers?page=2&per_page=6')->assertOk();

        $this->assertCount(6, $response->json('data'));
        $this->assertSame(2, $response->json('meta.current_page'));
        $this->assertSame(6, $response->json('meta.per_page'));
        $this->assertSame(13, $response->json('meta.total'));
        $this->assertSame(3, $response->json('meta.last_page'));
    }

    // ── per_page 截斷 ────────────────────────────────────────

    public function test_per_page_below_one_is_treated_as_one(): void
    {
        // 負數曾讓查詢沒有 LIMIT，等於一次回傳全部資料
        $this->createOffers(3);

        foreach (['-1', '0'] as $perPage) {
            $response = $this->getJson("/api/diving-offers?per_page={$perPage}")->assertOk();

            $this->assertCount(1, $response->json('data'), "per_page={$perPage}");
            $this->assertSame(1, $response->json('meta.per_page'));
            $this->assertSame(3, $response->json('meta.total'));
        }
    }

    public function test_per_page_above_limit_is_capped_at_50(): void
    {
        $this->createOffers(51);

        $response = $this->getJson('/api/diving-offers?per_page=51')->assertOk();

        $this->assertCount(50, $response->json('data'));
        $this->assertSame(50, $response->json('meta.per_page'));
    }

    public function test_non_integer_per_page_falls_back_to_default(): void
    {
        $this->createOffers(13);

        foreach (['per_page=abc', 'per_page=5.5', 'per_page[]=5'] as $query) {
            $response = $this->getJson("/api/diving-offers?{$query}")->assertOk();

            $this->assertCount(12, $response->json('data'), $query);
            $this->assertSame(12, $response->json('meta.per_page'), $query);
        }
    }

    // ── page 正規化 ──────────────────────────────────────────

    public function test_invalid_page_is_treated_as_first_page(): void
    {
        $this->createOffers(3);
        $firstPage = $this->getJson('/api/diving-offers?per_page=1&page=1')->assertOk()->json('data');

        foreach (['0', 'abc', '2abc'] as $page) {
            $response = $this->getJson("/api/diving-offers?per_page=1&page={$page}")->assertOk();

            $this->assertSame(1, $response->json('meta.current_page'), "page={$page}");
            $this->assertSame($firstPage, $response->json('data'), "page={$page}");
        }
    }

    // ── q／region／tag 驗證 ──────────────────────────────────

    public function test_array_search_parameters_return_422(): void
    {
        foreach (['q', 'region', 'tag'] as $field) {
            $response = $this->getJson("/api/diving-offers?{$field}[]=x")->assertStatus(422);

            $response->assertJsonPath('status', false);
            $response->assertJsonPath('message', '驗證失敗');
            $this->assertArrayHasKey($field, $response->json('errors'));
        }
    }

    public function test_too_long_search_term_returns_422_without_touching_database_or_cache(): void
    {
        $this->createOffers(1);
        Cache::flush();
        $tooLong = str_repeat('潛', 101);

        $this->assertFalse(Cache::has(OfferListCache::GENERATION_KEY), '前置條件：token 尚未建立');
        $writtenKeys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$writtenKeys) {
            $writtenKeys[] = $event->key;
        });

        $response = null;
        $queries = $this->countOfferQueriesWhile(function () use (&$response, $tooLong) {
            $response = $this->getJson('/api/diving-offers?q='.urlencode($tooLong));
        });

        $response->assertStatus(422);
        $response->assertJsonPath('status', false);
        $response->assertJsonPath('message', '驗證失敗');
        $this->assertArrayHasKey('q', $response->json('errors'));
        $this->assertSame(0, $queries, '驗證失敗不該查詢 diving_offers');

        // 不能在這裡呼叫 key() 取 key：那會自行建立 token，斷言在新舊實作都會通過
        $this->assertFalse(Cache::has(OfferListCache::GENERATION_KEY), '驗證失敗不該建立世代 token');
        $offerKeys = array_filter($writtenKeys, fn ($key) => str_contains($key, 'diving_offers'));
        $this->assertSame([], array_values($offerKeys), '驗證失敗不該寫入任何列表快取項目');
    }

    public function test_search_term_of_exactly_100_characters_is_accepted(): void
    {
        $this->createOffers(1);

        $response = $this->getJson('/api/diving-offers?q='.urlencode(str_repeat('潛', 100)))->assertOk();

        $this->assertSame([], $response->json('data'));
    }

    // ── 公開端點不因角色改變行為 ─────────────────────────────

    public function test_listing_behaves_the_same_for_every_role(): void
    {
        $this->createOffers(3);

        foreach (['member', 'provider', 'admin'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $clamped = $this->actingAs($user)->getJson('/api/diving-offers?per_page=-1')->assertOk();
            $this->assertCount(1, $clamped->json('data'), $role);

            $invalid = $this->actingAs($user)->getJson('/api/diving-offers?q[]=x')->assertStatus(422);
            $invalid->assertJsonPath('status', false);
        }
    }
}
