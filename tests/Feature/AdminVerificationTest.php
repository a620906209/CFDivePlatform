<?php

namespace Tests\Feature;

use App\Models\DivingOffer;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Notifications\ProviderVerificationApprovedNotification;
use App\Notifications\ProviderVerificationRejectedNotification;
use App\Services\OfferListCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\FiresDuringOfferListQuery;
use Tests\TestCase;

/**
 * Admin 審核裁決（provider-verification / admin-user-management 規格）。
 *
 * 審核是平台對教練資質的把關承諾：駁回必須有原因（教練的申訴與
 * 補正依據）、裁決必須走狀態機（不可對未送審者直接通過）、
 * 舊 toggle 後門必須保持關閉。
 */
class AdminVerificationTest extends TestCase
{
    use FiresDuringOfferListQuery;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function makeProvider(string $status): User
    {
        $provider = User::factory()->create(['role' => 'provider']);
        ProviderProfile::create(['user_id' => $provider->id, 'verification_status' => $status]);

        return $provider;
    }

    // ── 佇列 ─────────────────────────────────────────────────

    public function test_queue_defaults_to_pending_only(): void
    {
        $pending = $this->makeProvider('pending');
        $this->makeProvider('unsubmitted');
        $this->makeProvider('approved');

        $response = $this->actingAs($this->makeAdmin())->getJson('/api/admin/verifications');

        $response->assertOk();
        $ids = array_column($response->json('data'), 'user_id');
        $this->assertSame([$pending->id], $ids);
    }

    public function test_queue_can_filter_all_statuses(): void
    {
        $this->makeProvider('pending');
        $this->makeProvider('approved');

        $response = $this->actingAs($this->makeAdmin())->getJson('/api/admin/verifications?status=all');

        $this->assertCount(2, $response->json('data'));
    }

    // ── 裁決狀態機 ───────────────────────────────────────────

    public function test_approve_pending_provider_and_notify(): void
    {
        $provider = $this->makeProvider('pending');

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/approve")
            ->assertOk();

        $this->assertSame('approved', $provider->providerProfile->fresh()->verification_status->value);
        Notification::assertSentTo($provider, ProviderVerificationApprovedNotification::class);
    }

    public function test_reject_requires_reason(): void
    {
        $provider = $this->makeProvider('pending');

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/reject")
            ->assertStatus(422);

        $this->assertSame('pending', $provider->providerProfile->fresh()->verification_status->value);
    }

    public function test_reject_pending_provider_stores_reason_and_notifies(): void
    {
        $provider = $this->makeProvider('pending');

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/reject", ['reason' => '證照已過期'])
            ->assertOk();

        $profile = $provider->providerProfile->fresh();
        $this->assertSame('rejected', $profile->verification_status->value);
        $this->assertSame('證照已過期', $profile->rejection_reason);
        Notification::assertSentTo($provider, ProviderVerificationRejectedNotification::class);
    }

    public function test_cannot_approve_unsubmitted_provider(): void
    {
        $provider = $this->makeProvider('unsubmitted');

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/approve")
            ->assertStatus(422);
    }

    public function test_can_revoke_approved_provider_with_reason(): void
    {
        $provider = $this->makeProvider('approved');

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/reject", ['reason' => '收到檢舉，資料不實'])
            ->assertOk();

        $this->assertSame('rejected', $provider->providerProfile->fresh()->verification_status->value);
    }

    // ── 權限邊界與舊端點 ─────────────────────────────────────

    public function test_non_admin_cannot_access_verification_endpoints(): void
    {
        $provider = $this->makeProvider('pending');
        $member   = User::factory()->create(['role' => 'member']);

        $this->actingAs($member)->getJson('/api/admin/verifications')->assertStatus(403);
        $this->actingAs($member)
            ->putJson("/api/admin/verifications/{$provider->id}/approve")
            ->assertStatus(403);
        $this->actingAs($provider)
            ->putJson("/api/admin/verifications/{$provider->id}/approve")
            ->assertStatus(403);
    }

    // ── 列表查詢期間發生裁決（競態） ─────────────────────────

    private function makeOfferFor(User $provider, string $title): DivingOffer
    {
        return DivingOffer::create([
            'provider_id' => $provider->id,
            'title' => $title,
            'location' => 'Test',
            'spot' => 'Test Spot',
            'price' => 1000,
            'region' => '南部',
            'rating' => 0,
            'reviews' => 0,
        ]);
    }

    private function publicTitles(): array
    {
        return array_column($this->getJson('/api/diving-offers')->json('data'), 'title');
    }

    public function test_rejecting_provider_during_list_generation_hides_offer_from_later_lists(): void
    {
        $provider = $this->makeProvider('approved');
        $this->makeOfferFor($provider, 'Race Course');

        $fired = $this->fireOnceDuringOfferListQuery('data', function () use ($provider) {
            ProviderProfile::where('user_id', $provider->id)->update(['verification_status' => 'rejected']);
            app(OfferListCache::class)->invalidate();
        });

        $this->assertContains('Race Course', $this->publicTitles());
        $this->assertSame(1, $fired());

        $this->assertNotContains('Race Course', $this->publicTitles());
    }

    public function test_approving_provider_during_list_generation_shows_offer_in_later_lists(): void
    {
        $provider = $this->makeProvider('pending');
        $this->makeOfferFor($provider, 'Race Course');

        // 列表為空時沒有取資料查詢，改在筆數查詢觸發
        $fired = $this->fireOnceDuringOfferListQuery('count', function () use ($provider) {
            ProviderProfile::where('user_id', $provider->id)->update(['verification_status' => 'approved']);
            app(OfferListCache::class)->invalidate();
        });

        $this->assertNotContains('Race Course', $this->publicTitles());
        $this->assertSame(1, $fired());

        $this->assertContains('Race Course', $this->publicTitles());
    }

    public function test_approve_makes_offer_visible_in_cached_list(): void
    {
        $provider = $this->makeProvider('pending');
        $this->makeOfferFor($provider, 'Approve Course');
        $this->assertNotContains('Approve Course', $this->publicTitles());

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/approve")
            ->assertOk();

        $this->assertContains('Approve Course', $this->publicTitles());
    }

    public function test_reject_hides_offer_from_cached_list(): void
    {
        $provider = $this->makeProvider('approved');
        $this->makeOfferFor($provider, 'Reject Course');
        $this->assertContains('Reject Course', $this->publicTitles());

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/reject", ['reason' => '資料不實'])
            ->assertOk();

        $this->assertNotContains('Reject Course', $this->publicTitles());
    }

    /**
     * mock 的 invalidate() 在被呼叫當下斷言 transaction 已 commit 且驗證狀態已是新值。
     *
     * @return \Closure(): int 回傳 invalidate() 實際被呼叫的次數
     */
    private function expectInvalidateAfterStatusWrite(User $provider, string $expectedStatus): \Closure
    {
        $baseLevel = DB::transactionLevel();
        $calls = 0;

        $this->mock(OfferListCache::class)
            ->shouldReceive('invalidate')
            ->once()
            ->andReturnUsing(function () use ($provider, $expectedStatus, $baseLevel, &$calls) {
                $calls++;
                $this->assertSame($baseLevel, DB::transactionLevel());
                $this->assertSame(
                    $expectedStatus,
                    ProviderProfile::where('user_id', $provider->id)->first()->verification_status->value
                );
            });

        return function () use (&$calls): int {
            return $calls;
        };
    }

    public function test_approve_invalidates_after_write(): void
    {
        $provider = $this->makeProvider('pending');
        $calls = $this->expectInvalidateAfterStatusWrite($provider, 'approved');

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/approve")
            ->assertOk();

        $this->assertSame(1, $calls());
    }

    public function test_reject_invalidates_after_write(): void
    {
        $provider = $this->makeProvider('approved');
        $calls = $this->expectInvalidateAfterStatusWrite($provider, 'rejected');

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/verifications/{$provider->id}/reject", ['reason' => '資料不實'])
            ->assertOk();

        $this->assertSame(1, $calls());
    }

    public function test_legacy_toggle_verified_endpoint_is_removed(): void
    {
        $provider = $this->makeProvider('approved');

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/admin/providers/{$provider->id}/toggle-verified")
            ->assertStatus(404);
    }
}
