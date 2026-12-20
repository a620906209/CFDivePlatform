<?php

namespace Tests\Feature;

use App\Models\DivingOffer;
use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 課程列表與快取設定（api-cache-layer 規格）。
 *
 * 預設的 array store 不序列化，所以「快取存物件」在測試中永遠不會出問題；
 * 正式環境的 Redis 會序列化，Laravel 13 預設又禁止還原物件，
 * 一旦快取內容含物件，命中快取的請求就會壞掉。
 */
class DivingOfferCacheTest extends TestCase
{
    use RefreshDatabase;

    private function useSerializingArrayCache(): void
    {
        config(['cache.stores.array.serialize' => true]);
        app('cache')->forgetDriver('array');
    }

    private function createApprovedProvider(): User
    {
        $provider = User::factory()->create(['role' => 'provider']);
        ProviderProfile::create(['user_id' => $provider->id, 'verification_status' => 'approved']);

        return $provider;
    }

    private function createOffer(User $provider, string $title): DivingOffer
    {
        return DivingOffer::create([
            'provider_id' => $provider->id,
            'title' => $title,
            'location' => 'Kenting',
            'spot' => 'Test Spot',
            'price' => 3000,
            'region' => '南部',
            'rating' => 0,
            'reviews' => 0,
        ]);
    }

    private function listedTitles(): array
    {
        return array_column($this->getJson('/api/diving-offers')->json('data'), 'title');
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

    private function listCacheKey(): string
    {
        return 'diving_offers_'.md5(serialize([
            'q' => null, 'region' => null, 'tag' => null, 'per_page' => 12, 'page' => 1,
        ]));
    }

    // ── 設定 ─────────────────────────────────────────────────

    public function test_cache_config_forbids_unserializing_objects(): void
    {
        // 明確鎖住設定：被刪掉或改成白名單時，等於放寬 Laravel 13 防止反序列化攻擊的預設值
        $this->assertFalse(config('cache.serializable_classes'));
    }

    public function test_serializing_cache_refuses_to_restore_objects(): void
    {
        // 只斷言設定值無法證明 Laravel 真的照設定拒絕還原物件；快取被汙染時，能還原物件就可能被物件注入
        $this->useSerializingArrayCache();
        Cache::store('array')->put('object_probe', collect([1]), 60);

        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, Cache::store('array')->get('object_probe'));
    }

    // ── 命中快取 ─────────────────────────────────────────────

    public function test_index_is_identical_when_served_from_a_serializing_cache(): void
    {
        // 命中快取的回應必須與未命中時一致，否則使用者會隨機看到壞掉的課程列表
        $this->useSerializingArrayCache();
        $provider = $this->createApprovedProvider();
        $this->createOffer($provider, 'Course A');
        $this->createOffer($provider, 'Course B');

        $first = $this->getJson('/api/diving-offers');
        $second = null;
        $queries = $this->countOfferQueriesWhile(function () use (&$second) {
            $second = $this->getJson('/api/diving-offers');
        });

        $first->assertOk();
        $second->assertOk();
        $this->assertCount(2, $first->json('data'));
        $this->assertCount(2, $second->json('data'));
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame(0, $queries, '第二次請求應命中快取，不該再查詢 diving_offers');
    }

    public function test_index_second_identical_request_does_not_query_offers(): void
    {
        // 快取的目的是省 DB 查詢；沒命中等於快取形同虛設
        $this->createOffer($this->createApprovedProvider(), 'Course A');
        $this->getJson('/api/diving-offers')->assertOk();

        $queries = $this->countOfferQueriesWhile(fn () => $this->getJson('/api/diving-offers')->assertOk());

        $this->assertSame(0, $queries);
    }

    // ── cache key 只由正規化參數組成 ─────────────────────────

    public function test_unrelated_query_parameters_share_the_same_cache(): void
    {
        // 任意加無關參數就產生新快取，等於讓每次請求都打到資料庫
        $this->createOffer($this->createApprovedProvider(), 'Course A');
        $this->getJson('/api/diving-offers')->assertOk();

        foreach (['x=1', 'x=2'] as $query) {
            $queries = $this->countOfferQueriesWhile(fn () => $this->getJson("/api/diving-offers?{$query}")->assertOk());

            $this->assertSame(0, $queries, $query);
        }
    }

    public function test_per_page_values_clamped_to_the_same_number_share_the_same_cache(): void
    {
        $this->createOffer($this->createApprovedProvider(), 'Course A');
        $this->getJson('/api/diving-offers?per_page=50')->assertOk();

        foreach (['per_page=51', 'per_page=999'] as $query) {
            $queries = $this->countOfferQueriesWhile(fn () => $this->getJson("/api/diving-offers?{$query}")->assertOk());

            $this->assertSame(0, $queries, $query);
        }
    }

    public function test_different_pages_do_not_share_the_same_cache(): void
    {
        // key 若用原始 page 字串或漏掉 page，第 2 頁會拿到第 1 頁的快取內容
        $provider = $this->createApprovedProvider();
        $this->createOffer($provider, 'Course A');
        $second = $this->createOffer($provider, 'Course B');
        $this->createOffer($provider, 'Course C');
        $this->getJson('/api/diving-offers?per_page=1&page=2abc')->assertOk();

        $response = $this->getJson('/api/diving-offers?per_page=1&page=2')->assertOk();

        $this->assertSame(2, $response->json('meta.current_page'));
        $this->assertSame($second->id, $response->json('data.0.id'));
    }

    public function test_page_values_normalized_to_the_same_number_share_the_same_cache(): void
    {
        // key 若用原始 page 字串，page=2abc、2abd… 每種寫法都會各自產生新快取
        $provider = $this->createApprovedProvider();
        $this->createOffer($provider, 'Course A');
        $this->createOffer($provider, 'Course B');
        $this->createOffer($provider, 'Course C');
        $this->getJson('/api/diving-offers?per_page=1&page=2abc')->assertOk();

        foreach (['page=1', 'page=0', 'page=abc'] as $query) {
            $queries = $this->countOfferQueriesWhile(fn () => $this->getJson("/api/diving-offers?per_page=1&{$query}")->assertOk());

            $this->assertSame(0, $queries, $query);
        }
    }

    // ── 教練異動課程後清除快取 ───────────────────────────────

    public function test_provider_creating_an_offer_clears_cached_list(): void
    {
        $provider = $this->createApprovedProvider();
        $this->createOffer($provider, 'Existing Course');
        $this->listedTitles();
        $this->assertTrue(Cache::tags(['diving_offers'])->has($this->listCacheKey()), '前置條件：快取已暖好');

        $this->actingAs($provider)->postJson('/api/provider/offers', [
            'title' => 'Brand New Course', 'location' => 'Kenting', 'price' => 5000, 'region' => '南部',
        ])->assertCreated();

        $this->assertContains('Brand New Course', $this->listedTitles());
    }

    public function test_provider_updating_an_offer_clears_cached_list(): void
    {
        $provider = $this->createApprovedProvider();
        $offer = $this->createOffer($provider, 'Old Title');
        $this->listedTitles();
        $this->assertTrue(Cache::tags(['diving_offers'])->has($this->listCacheKey()), '前置條件：快取已暖好');

        $this->actingAs($provider)->putJson("/api/provider/offers/{$offer->id}", ['title' => 'New Title'])->assertOk();

        $titles = $this->listedTitles();
        $this->assertContains('New Title', $titles);
        $this->assertNotContains('Old Title', $titles);
    }

    public function test_provider_deleting_an_offer_clears_cached_list(): void
    {
        $provider = $this->createApprovedProvider();
        $offer = $this->createOffer($provider, 'Doomed Course');
        $this->listedTitles();
        $this->assertTrue(Cache::tags(['diving_offers'])->has($this->listCacheKey()), '前置條件：快取已暖好');

        $this->actingAs($provider)->deleteJson("/api/provider/offers/{$offer->id}")->assertOk();

        $this->assertNotContains('Doomed Course', $this->listedTitles());
    }
}
