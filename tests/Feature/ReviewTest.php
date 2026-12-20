<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\CourseSchedule;
use App\Models\DivingOffer;
use App\Models\ProviderProfile;
use App\Models\Review;
use App\Models\ReviewVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    use RefreshDatabase;

    // ── 測試資料建立輔助 ─────────────────────────────────────

    private function createMember(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['role' => 'member'], $attrs));
    }

    private function createAdmin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function createOffer(): DivingOffer
    {
        $provider = User::factory()->create(['role' => 'provider']);
        // 公開評價端點僅對已驗證教練的課程開放（provider-verification 規格）
        ProviderProfile::create(['user_id' => $provider->id, 'verification_status' => 'approved']);

        return DivingOffer::create([
            'provider_id' => $provider->id,
            'title' => '測試潛水課程',
            'location' => '台北',
            'spot' => '龍洞',
            'rating' => 0,
            'reviews' => 0,
            'price' => 3000,
            'badges' => [],
            'description' => '測試用課程',
            'tag' => 'beginner',
            'region' => 'north',
        ]);
    }

    private function createCompletedBooking(User $member, DivingOffer $offer): Booking
    {
        $schedule = CourseSchedule::create([
            'diving_offer_id' => $offer->id,
            'provider_id' => $offer->provider_id,
            'scheduled_date' => now()->subDays(7)->toDateString(),
            'start_time' => '09:00:00',
            'max_participants' => 10,
            'current_participants' => 1,
            'status' => 'open',
        ]);

        return Booking::create([
            'schedule_id' => $schedule->id,
            'member_id' => $member->id,
            'participants' => 1,
            'total_price' => $offer->price,
            'status' => BookingStatus::Completed->value,
        ]);
    }

    private function createReview(User $member, DivingOffer $offer, array $attrs = []): Review
    {
        return Review::create(array_merge([
            'diving_offer_id' => $offer->id,
            'member_id' => $member->id,
            'rating' => 5,
            'comment' => '很棒的課程！',
        ], $attrs));
    }

    // ── 公開列表 ─────────────────────────────────────────────

    public function test_public_list_returns_empty_summary_when_no_reviews(): void
    {
        $offer = $this->createOffer();

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews");

        $response->assertOk()
            ->assertJson([
                'status' => true,
                'data' => [
                    'summary' => [
                        'average' => 0,
                        'total' => 0,
                    ],
                    'reviews' => [],
                ],
            ]);
    }

    public function test_public_list_returns_distribution_with_all_keys(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createReview($member, $offer, ['rating' => 5]);

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews");

        $dist = $response->json('data.summary.distribution');
        $this->assertArrayHasKey('1', $dist);
        $this->assertArrayHasKey('2', $dist);
        $this->assertArrayHasKey('3', $dist);
        $this->assertArrayHasKey('4', $dist);
        $this->assertArrayHasKey('5', $dist);
        $this->assertEquals(1, $dist['5']);
        $this->assertEquals(0, $dist['1']);
    }

    // ── 評價分布快取（api-cache-layer）────────────────────────

    /**
     * 預設的 array store 不序列化，所以「快取存物件」在測試中永遠不會出問題；
     * 正式環境的 Redis 會序列化，升級 Laravel 13 後物件還原會失敗。
     * 開啟序列化讓測試走跟 Redis 一樣的路徑。
     */
    private function useSerializingArrayCache(): void
    {
        config(['cache.stores.array.serialize' => true]);
        app('cache')->forgetDriver('array');
    }

    private function createMixedRatingReviews(DivingOffer $offer): void
    {
        $this->createReview($this->createMember(), $offer, ['rating' => 3]);
        $this->createReview($this->createMember(), $offer, ['rating' => 3]);
        $this->createReview($this->createMember(), $offer, ['rating' => 5]);
    }

    public function test_distribution_maps_each_star_to_its_own_count(): void
    {
        // 前端依星等鍵畫長條圖；鍵被重新編號會讓 3 星的數量顯示在別的星等上
        $offer = $this->createOffer();
        $this->createMixedRatingReviews($offer);

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews");

        $response->assertOk();
        $this->assertSame(
            '{"1":0,"2":0,"3":2,"4":0,"5":1}',
            json_encode($response->json('data.summary.distribution'))
        );
    }

    public function test_distribution_is_identical_when_served_from_a_serializing_cache(): void
    {
        // 命中快取時回傳內容必須與未命中時一致；快取內容只能是陣列，不能是物件
        $this->useSerializingArrayCache();
        $offer = $this->createOffer();
        $this->createMixedRatingReviews($offer);
        $expected = '{"1":0,"2":0,"3":2,"4":0,"5":1}';

        $first = $this->getJson("/api/diving-offers/{$offer->id}/reviews");

        $this->assertIsArray(
            Cache::get("offer_review_distribution_{$offer->id}"),
            '快取內容必須是陣列，物件在 Laravel 13 預設會無法還原'
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $second = $this->getJson("/api/diving-offers/{$offer->id}/reviews");
        $groupByQueries = collect(DB::getQueryLog())
            ->filter(fn ($query) => stripos($query['query'], 'group by') !== false);

        $first->assertOk();
        $second->assertOk();
        $this->assertSame($expected, json_encode($first->json('data.summary.distribution')));
        $this->assertSame($expected, json_encode($second->json('data.summary.distribution')));
        $this->assertCount(0, $groupByQueries, '第二次請求應命中快取，不該再執行 GROUP BY 查詢');
    }

    public function test_distribution_second_request_does_not_run_group_by_query(): void
    {
        // 分布統計要掃整張 reviews 表，快取沒命中就失去存在的意義
        $offer = $this->createOffer();
        $this->createMixedRatingReviews($offer);
        $this->getJson("/api/diving-offers/{$offer->id}/reviews")->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/diving-offers/{$offer->id}/reviews")->assertOk();
        $groupByQueries = collect(DB::getQueryLog())
            ->filter(fn ($query) => stripos($query['query'], 'group by') !== false);

        $this->assertCount(0, $groupByQueries);
    }

    public function test_creating_review_clears_distribution_cache(): void
    {
        // 評價異動後不清快取，使用者會看到過期的星等分布
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createCompletedBooking($member, $offer);
        $this->getJson("/api/diving-offers/{$offer->id}/reviews")->assertOk();
        $this->assertTrue(Cache::has("offer_review_distribution_{$offer->id}"), '前置條件：快取已暖好');

        $this->actingAs($member)->postJson('/api/member/reviews', [
            'diving_offer_id' => $offer->id, 'rating' => 4, 'comment' => '不錯',
        ])->assertCreated();

        $this->assertFalse(Cache::has("offer_review_distribution_{$offer->id}"));
    }

    public function test_updating_review_clears_distribution_cache(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer);
        $this->getJson("/api/diving-offers/{$offer->id}/reviews")->assertOk();
        $this->assertTrue(Cache::has("offer_review_distribution_{$offer->id}"), '前置條件：快取已暖好');

        $this->actingAs($member)->putJson("/api/member/reviews/{$review->id}", [
            'rating' => 2, 'comment' => '改變心意',
        ])->assertOk();

        $this->assertFalse(Cache::has("offer_review_distribution_{$offer->id}"));
    }

    public function test_deleting_review_clears_distribution_cache(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer);
        $this->getJson("/api/diving-offers/{$offer->id}/reviews")->assertOk();
        $this->assertTrue(Cache::has("offer_review_distribution_{$offer->id}"), '前置條件：快取已暖好');

        $this->actingAs($member)->deleteJson("/api/member/reviews/{$review->id}")->assertOk();

        $this->assertFalse(Cache::has("offer_review_distribution_{$offer->id}"));
    }

    public function test_public_list_anonymous_user_has_no_is_mine_field(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createReview($member, $offer);

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews");

        $review = $response->json('data.reviews.0');
        $this->assertArrayNotHasKey('is_mine', $review);
        $this->assertFalse($review['has_voted']);
        $this->assertEquals('匿名潛水者', $review['reviewer_name']);
    }

    public function test_public_list_authenticated_user_has_is_mine_field(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createReview($member, $offer);

        $response = $this->actingAs($member)->getJson("/api/diving-offers/{$offer->id}/reviews");

        $review = $response->json('data.reviews.0');
        $this->assertArrayHasKey('is_mine', $review);
        $this->assertTrue($review['is_mine']);
    }

    public function test_public_list_has_voted_is_true_when_voted(): void
    {
        $owner = $this->createMember();
        $voter = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($owner, $offer);
        ReviewVote::create(['review_id' => $review->id, 'member_id' => $voter->id, 'created_at' => now()]);

        $response = $this->actingAs($voter)->getJson("/api/diving-offers/{$offer->id}/reviews");

        $this->assertTrue($response->json('data.reviews.0.has_voted'));
    }

    public function test_public_list_sort_by_helpful(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $r1 = $this->createReview($member, $offer, ['rating' => 3, 'helpful_count' => 10]);
        // Need a second review but UNIQUE constraint prevents same member/offer
        // So create another member
        $member2 = $this->createMember();
        $r2 = $this->createReview($member2, $offer, ['rating' => 5, 'helpful_count' => 1]);

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews?sort=helpful");

        $ids = $response->json('data.reviews.*.id');
        $this->assertEquals($r1->id, $ids[0]);
    }

    public function test_public_list_sort_by_rating(): void
    {
        $member1 = $this->createMember();
        $member2 = $this->createMember();
        $offer = $this->createOffer();
        $r1 = $this->createReview($member1, $offer, ['rating' => 2]);
        $r2 = $this->createReview($member2, $offer, ['rating' => 5]);

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews?sort=rating");

        $ids = $response->json('data.reviews.*.id');
        $this->assertEquals($r2->id, $ids[0]);
    }

    public function test_public_list_sort_by_newest(): void
    {
        $member1 = $this->createMember();
        $member2 = $this->createMember();
        $offer = $this->createOffer();
        $r1 = $this->createReview($member1, $offer);
        $r2 = $this->createReview($member2, $offer);

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews?sort=newest");

        $ids = $response->json('data.reviews.*.id');
        $this->assertEquals($r2->id, $ids[0]);
    }

    // ── 公開列表分頁參數 ─────────────────────────────────────

    private function createReviews(DivingOffer $offer, int $count): array
    {
        $reviews = [];
        for ($i = 0; $i < $count; $i++) {
            $reviews[] = $this->createReview($this->createMember(), $offer);
        }

        return $reviews;
    }

    public function test_public_list_per_page_above_limit_is_capped_at_50(): void
    {
        $offer = $this->createOffer();
        $this->createReview($this->createMember(), $offer);

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews?per_page=200")->assertOk();

        $this->assertSame(50, $response->json('data.meta.per_page'));
    }

    public function test_public_list_per_page_below_one_is_treated_as_one(): void
    {
        // 負數曾讓查詢沒有 LIMIT，等於一次回傳全部評價
        $offer = $this->createOffer();
        $this->createReviews($offer, 3);

        foreach (['-1', '0'] as $perPage) {
            $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews?per_page={$perPage}")->assertOk();

            $this->assertCount(1, $response->json('data.reviews'), "per_page={$perPage}");
            $this->assertSame(1, $response->json('data.meta.per_page'));
            $this->assertSame(3, $response->json('data.meta.total'));
        }
    }

    public function test_public_list_non_integer_per_page_falls_back_to_default(): void
    {
        $offer = $this->createOffer();
        $this->createReviews($offer, 21);

        foreach (['per_page=abc', 'per_page[]=5'] as $query) {
            $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews?{$query}")->assertOk();

            $this->assertCount(20, $response->json('data.reviews'), $query);
            $this->assertSame(20, $response->json('data.meta.per_page'), $query);
        }
    }

    public function test_public_list_returns_summary_and_pagination_meta_for_anonymous_user(): void
    {
        $offer = $this->createOffer();
        $this->createReviews($offer, 3);

        $response = $this->getJson("/api/diving-offers/{$offer->id}/reviews?per_page=2&page=2")->assertOk();

        $response->assertJsonStructure(['data' => ['summary' => ['average', 'total', 'distribution']]]);
        $this->assertSame(
            ['current_page' => 2, 'last_page' => 2, 'per_page' => 2, 'total' => 3],
            $response->json('data.meta')
        );
        $reviews = $response->json('data.reviews');
        $this->assertCount(1, $reviews);
        foreach ($reviews as $review) {
            $this->assertSame('匿名潛水者', $review['reviewer_name']);
            $this->assertArrayNotHasKey('is_mine', $review);
            $this->assertFalse($review['has_voted']);
        }
    }

    public function test_public_list_loads_votes_with_a_single_query(): void
    {
        // votes 若逐筆 lazy load，評價越多查詢越多
        $offer = $this->createOffer();
        $viewer = $this->createMember();
        $reviews = $this->createReviews($offer, 3);
        foreach ($reviews as $review) {
            ReviewVote::create(['review_id' => $review->id, 'member_id' => $viewer->id, 'created_at' => now()]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($viewer)->getJson("/api/diving-offers/{$offer->id}/reviews")->assertOk();
        $voteQueries = collect(DB::getQueryLog())
            ->filter(fn ($query) => stripos($query['query'], 'review_votes') !== false)
            ->count();

        $this->assertSame(1, $voteQueries);
        foreach ($response->json('data.reviews') as $review) {
            $this->assertTrue($review['has_voted']);
        }
    }

    // ── 新增評價 ──────────────────────────────────────────────

    public function test_guest_cannot_create_review(): void
    {
        $offer = $this->createOffer();
        $this->postJson('/api/member/reviews', [
            'diving_offer_id' => $offer->id,
            'rating' => 5,
            'comment' => '很棒',
        ])->assertUnauthorized();
    }

    public function test_member_cannot_review_without_completed_booking(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();

        $this->actingAs($member)->postJson('/api/member/reviews', [
            'diving_offer_id' => $offer->id,
            'rating' => 5,
            'comment' => '很棒',
        ])->assertStatus(403)
            ->assertJson(['message' => '須完成此課程後才能評價']);
    }

    public function test_member_can_create_review_with_completed_booking(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createCompletedBooking($member, $offer);

        $response = $this->actingAs($member)->postJson('/api/member/reviews', [
            'diving_offer_id' => $offer->id,
            'rating' => 5,
            'comment' => '課程很棒！',
        ]);

        $response->assertStatus(201)
            ->assertJson(['status' => true]);

        $this->assertDatabaseHas('reviews', [
            'diving_offer_id' => $offer->id,
            'member_id' => $member->id,
            'rating' => 5,
        ]);
    }

    public function test_create_review_recalculates_offer_rating(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createCompletedBooking($member, $offer);

        $this->actingAs($member)->postJson('/api/member/reviews', [
            'diving_offer_id' => $offer->id,
            'rating' => 4,
            'comment' => '不錯',
        ]);

        $offer->refresh();
        $this->assertEquals(4.0, $offer->rating);
        $this->assertEquals(1, $offer->reviews);
    }

    public function test_member_cannot_review_same_offer_twice(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createCompletedBooking($member, $offer);
        $this->createReview($member, $offer);

        $this->actingAs($member)->postJson('/api/member/reviews', [
            'diving_offer_id' => $offer->id,
            'rating' => 3,
            'comment' => '重複',
        ])->assertStatus(422)
            ->assertJson(['message' => '已評價，如需修改請使用編輯功能']);
    }

    public function test_create_review_validates_rating_range(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createCompletedBooking($member, $offer);

        $this->actingAs($member)->postJson('/api/member/reviews', [
            'diving_offer_id' => $offer->id,
            'rating' => 6,
            'comment' => '超出範圍',
        ])->assertStatus(422);
    }

    // ── 修改評價 ──────────────────────────────────────────────

    public function test_member_can_update_own_review(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer);

        $this->actingAs($member)->putJson("/api/member/reviews/{$review->id}", [
            'rating' => 3,
            'comment' => '修改後的評論',
        ])->assertOk()->assertJson(['status' => true]);

        $this->assertEquals(3, $review->fresh()->rating);
    }

    public function test_member_cannot_update_others_review(): void
    {
        $owner = $this->createMember();
        $other = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($owner, $offer);

        $this->actingAs($other)->putJson("/api/member/reviews/{$review->id}", [
            'rating' => 1,
        ])->assertStatus(403)
            ->assertJson(['message' => '無權修改此評價']);
    }

    public function test_update_creates_review_edit_and_sets_is_edited(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer, ['rating' => 5, 'comment' => '原始評論']);

        $this->actingAs($member)->putJson("/api/member/reviews/{$review->id}", [
            'rating' => 4,
            'comment' => '修改後',
        ]);

        $this->assertDatabaseHas('review_edits', [
            'review_id' => $review->id,
            'old_rating' => 5,
        ]);
        $this->assertTrue($review->fresh()->is_edited);
    }

    public function test_second_update_overwrites_review_edit(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer, ['rating' => 5]);

        $this->actingAs($member)->putJson("/api/member/reviews/{$review->id}", ['rating' => 4]);
        $this->actingAs($member)->putJson("/api/member/reviews/{$review->id}", ['rating' => 3]);

        $this->assertDatabaseCount('review_edits', 1);
        $this->assertEquals(3, $review->fresh()->rating);
    }

    public function test_update_review_recalculates_offer_rating(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer, ['rating' => 5]);
        // Manually set offer rating to 5 first
        $offer->update(['rating' => 5, 'reviews' => 1]);

        $this->actingAs($member)->putJson("/api/member/reviews/{$review->id}", ['rating' => 2]);

        $offer->refresh();
        $this->assertEquals(2.0, $offer->rating);
    }

    // ── 刪除評價 ──────────────────────────────────────────────

    public function test_member_can_delete_own_review(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer);

        $this->actingAs($member)->deleteJson("/api/member/reviews/{$review->id}")
            ->assertOk()->assertJson(['status' => true]);

        $this->assertDatabaseMissing('reviews', ['id' => $review->id]);
    }

    public function test_member_cannot_delete_others_review(): void
    {
        $owner = $this->createMember();
        $other = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($owner, $offer);

        $this->actingAs($other)->deleteJson("/api/member/reviews/{$review->id}")
            ->assertStatus(403)
            ->assertJson(['message' => '無權刪除此評價']);
    }

    public function test_delete_review_recalculates_offer_rating(): void
    {
        $member1 = $this->createMember();
        $member2 = $this->createMember();
        $offer = $this->createOffer();
        $r1 = $this->createReview($member1, $offer, ['rating' => 4]);
        $r2 = $this->createReview($member2, $offer, ['rating' => 2]);
        $offer->update(['rating' => 3.0, 'reviews' => 2]);

        $this->actingAs($member2)->deleteJson("/api/member/reviews/{$r2->id}");

        $offer->refresh();
        $this->assertEquals(4.0, $offer->rating);
        $this->assertEquals(1, $offer->reviews);
    }

    public function test_delete_review_resets_offer_rating_to_zero_when_no_reviews(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer);
        $offer->update(['rating' => 5.0, 'reviews' => 1]);

        $this->actingAs($member)->deleteJson("/api/member/reviews/{$review->id}");

        $offer->refresh();
        $this->assertEquals(0, $offer->rating);
        $this->assertEquals(0, $offer->reviews);
    }

    // ── 有幫助投票 ────────────────────────────────────────────

    public function test_guest_cannot_vote(): void
    {
        $owner = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($owner, $offer);

        $this->postJson("/api/reviews/{$review->id}/helpful")
            ->assertUnauthorized();
    }

    public function test_member_cannot_vote_own_review(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer);

        $this->actingAs($member)->postJson("/api/reviews/{$review->id}/helpful")
            ->assertStatus(422)
            ->assertJson(['message' => '不可對自己的評價投票']);
    }

    public function test_member_can_vote_helpful(): void
    {
        $owner = $this->createMember();
        $voter = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($owner, $offer);

        $response = $this->actingAs($voter)->postJson("/api/reviews/{$review->id}/helpful");

        $response->assertOk()
            ->assertJson(['data' => ['helpful_count' => 1, 'has_voted' => true]]);

        $this->assertDatabaseHas('review_votes', [
            'review_id' => $review->id,
            'member_id' => $voter->id,
        ]);
    }

    public function test_second_vote_toggles_off(): void
    {
        $owner = $this->createMember();
        $voter = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($owner, $offer);

        $this->actingAs($voter)->postJson("/api/reviews/{$review->id}/helpful");
        $response = $this->actingAs($voter)->postJson("/api/reviews/{$review->id}/helpful");

        $response->assertOk()
            ->assertJson(['data' => ['helpful_count' => 0, 'has_voted' => false]]);

        $this->assertDatabaseMissing('review_votes', [
            'review_id' => $review->id,
            'member_id' => $voter->id,
        ]);
    }

    public function test_helpful_count_does_not_go_below_zero(): void
    {
        $owner = $this->createMember();
        $voter = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($owner, $offer, ['helpful_count' => 0]);

        // Force a vote record without incrementing (edge case simulation)
        ReviewVote::create(['review_id' => $review->id, 'member_id' => $voter->id, 'created_at' => now()]);

        $response = $this->actingAs($voter)->postJson("/api/reviews/{$review->id}/helpful");

        $this->assertGreaterThanOrEqual(0, $response->json('data.helpful_count'));
    }

    // ── Admin 評價管理 ────────────────────────────────────────

    public function test_admin_can_list_all_reviews(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $this->createReview($member, $offer);

        $admin = $this->createAdmin();
        $response = $this->actingAs($admin)->getJson('/api/admin/reviews');

        $response->assertOk()->assertJson(['status' => true]);
        $this->assertCount(1, $response->json('data'));

        $item = $response->json('data.0');
        $this->assertArrayHasKey('offer_title', $item);
        $this->assertArrayHasKey('member_email', $item);
        $this->assertArrayHasKey('rating', $item);
        $this->assertArrayHasKey('comment', $item);
    }

    public function test_admin_can_delete_review(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer);

        $admin = $this->createAdmin();
        $this->actingAs($admin)->deleteJson("/api/admin/reviews/{$review->id}")
            ->assertOk()->assertJson(['status' => true]);

        $this->assertDatabaseMissing('reviews', ['id' => $review->id]);
    }

    public function test_admin_delete_recalculates_offer_rating(): void
    {
        $member = $this->createMember();
        $offer = $this->createOffer();
        $review = $this->createReview($member, $offer, ['rating' => 5]);
        $offer->update(['rating' => 5.0, 'reviews' => 1]);

        $admin = $this->createAdmin();
        $this->actingAs($admin)->deleteJson("/api/admin/reviews/{$review->id}");

        $offer->refresh();
        $this->assertEquals(0, $offer->rating);
        $this->assertEquals(0, $offer->reviews);
    }

    public function test_non_admin_cannot_access_admin_reviews(): void
    {
        $member = $this->createMember();
        $this->actingAs($member)->getJson('/api/admin/reviews')
            ->assertForbidden();
    }
}
