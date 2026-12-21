<?php

namespace Tests\Feature;

use App\Models\DivingOffer;
use App\Models\MemberProfile;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\AccountStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\FiresDuringOfferListQuery;
use Tests\TestCase;

/**
 * Admin 使用者管理（admin-user-management 規格）。
 *
 * 列表端點必須依 role 過濾，否則 admin 介面會混入不同角色資料；
 * toggle-verified 的快取清除副作用已由 DivingOfferVisibilityTest 覆蓋，
 * 這裡只驗資料庫欄位變更與 HTTP 200。
 */
class AdminUserManagementTest extends TestCase
{
    use FiresDuringOfferListQuery;
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function makeMember(): User
    {
        $member = User::factory()->create(['role' => 'member']);
        MemberProfile::create(['user_id' => $member->id]);

        return $member;
    }

    private function makeProvider(string $verificationStatus = 'unsubmitted'): User
    {
        $provider = User::factory()->create(['role' => 'provider']);
        ProviderProfile::create(['user_id' => $provider->id, 'verification_status' => $verificationStatus]);

        return $provider;
    }

    // ── 列表 ─────────────────────────────────────────────────

    public function test_admin_lists_members_only(): void
    {
        $admin = $this->makeAdmin();
        $member = $this->makeMember();
        $provider = $this->makeProvider();

        $response = $this->actingAs($admin)->getJson('/api/admin/members');

        $response->assertOk()->assertJsonPath('status', true);

        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($member->id, $ids);
        $this->assertNotContains($provider->id, $ids);
    }

    public function test_admin_lists_providers_only(): void
    {
        $admin = $this->makeAdmin();
        $member = $this->makeMember();
        $provider = $this->makeProvider();

        $response = $this->actingAs($admin)->getJson('/api/admin/providers');

        $response->assertOk()->assertJsonPath('status', true);

        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($provider->id, $ids);
        $this->assertNotContains($member->id, $ids);
    }

    // ── toggle-active ────────────────────────────────────────

    public function test_admin_toggles_member_active_status(): void
    {
        $admin = $this->makeAdmin();
        // is_active 預設由 DB 決定，factory 不設值；直接測試 toggle 的翻轉效果
        $member = User::factory()->create(['role' => 'member', 'is_active' => true]);

        $this->actingAs($admin)
            ->putJson("/api/admin/members/{$member->id}/toggle-active")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'is_active' => false,
        ]);
    }

    // ── toggle-active：token 與公開課程快取 ──────────────────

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

    /** @return array<int, string> */
    private function publicTitles(): array
    {
        return array_column($this->getJson('/api/diving-offers')->json('data'), 'title');
    }

    public function test_toggle_response_format_and_tokens_for_member_and_provider(): void
    {
        $admin = $this->makeAdmin();

        foreach (['member' => $this->makeMember(), 'provider' => $this->makeProvider('approved')] as $role => $user) {
            $user->createToken('a');
            $user->createToken('b');

            $this->actingAs($admin)
                ->putJson("/api/admin/{$role}s/{$user->id}/toggle-active")
                ->assertOk()
                ->assertJsonStructure(['status', 'message', 'data' => ['is_active']])
                ->assertJsonPath('status', true)
                ->assertJsonPath('message', '帳號已停用')
                ->assertJsonPath('data.is_active', false);
            $this->assertSame(0, $user->tokens()->count());

            // 啟用不發出 token
            $this->actingAs($admin)
                ->putJson("/api/admin/{$role}s/{$user->id}/toggle-active")
                ->assertOk()
                ->assertJsonPath('message', '帳號已啟用')
                ->assertJsonPath('data.is_active', true);
            $this->assertSame(0, $user->tokens()->count());
        }
    }

    public function test_deactivating_provider_flushes_cached_public_list_immediately_and_reactivation_restores(): void
    {
        $admin = $this->makeAdmin();
        $provider = $this->makeProvider('approved');
        $this->makeOfferFor($provider, 'Cached Course');

        // 先打一次列表讓結果進快取
        $this->assertContains('Cached Course', $this->publicTitles());

        $this->actingAs($admin)->putJson("/api/admin/providers/{$provider->id}/toggle-active")->assertOk();
        $this->assertNotContains('Cached Course', $this->publicTitles());

        $this->actingAs($admin)->putJson("/api/admin/providers/{$provider->id}/toggle-active")->assertOk();
        $this->assertContains('Cached Course', $this->publicTitles());
    }

    public function test_deactivating_provider_during_list_generation_hides_offer_from_later_lists(): void
    {
        $admin = $this->makeAdmin();
        $provider = $this->makeProvider('approved');
        $this->makeOfferFor($provider, 'Race Course');

        $fired = $this->fireOnceDuringOfferListQuery('data', function () use ($provider) {
            app(AccountStatusService::class)->toggleActive($provider);
        });

        // 第一次請求讀到停用前的資料，之後才寫入快取；停用與失效發生在這兩者之間
        $this->assertContains('Race Course', $this->publicTitles());
        $this->assertSame(1, $fired());

        $this->assertNotContains('Race Course', $this->publicTitles());
    }

    public function test_cache_flush_failure_does_not_affect_toggle_result(): void
    {
        Exceptions::fake();
        $admin = $this->makeAdmin();
        $provider = $this->makeProvider('approved');
        $offer = $this->makeOfferFor($provider, 'Stale Course');
        $provider->createToken('a');
        $this->assertContains('Stale Course', $this->publicTitles());

        // 只讓清除失敗，快取本身仍可讀寫
        $this->partialMock(AccountStatusService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()
                ->shouldReceive('flushOfferCache')
                ->andThrow(new RuntimeException('flush failed'));
        });

        $this->actingAs($admin)
            ->putJson("/api/admin/providers/{$provider->id}/toggle-active")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse((bool) $provider->fresh()->is_active);
        $this->assertSame(0, $provider->tokens()->count());
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'flush failed');

        // 不經列表快取的端點立即生效
        $this->getJson("/api/diving-offers/{$offer->id}")->assertStatus(404);

        // 列表仍是快取內容：179 秒仍含，181 秒（TTL 180 秒到期）後才不含
        $this->travel(179)->seconds();
        $this->assertContains('Stale Course', $this->publicTitles());
        $this->travel(2)->seconds();
        $this->assertNotContains('Stale Course', $this->publicTitles());
    }

    public function test_cache_is_flushed_only_after_status_change_is_committed(): void
    {
        $admin = $this->makeAdmin();
        $provider = $this->makeProvider('approved');
        $baseLevel = DB::transactionLevel();
        $expected = [];
        $calls = 0;

        $this->partialMock(AccountStatusService::class, function ($mock) use ($provider, $baseLevel, &$expected, &$calls) {
            $mock->shouldAllowMockingProtectedMethods()
                ->shouldReceive('flushOfferCache')
                ->andReturnUsing(function () use ($provider, $baseLevel, &$expected, &$calls) {
                    $calls++;
                    // 清除快取當下，transaction 必須已 commit，資料庫也已是新值
                    $this->assertSame($baseLevel, DB::transactionLevel());
                    $this->assertSame(
                        $expected[$calls - 1],
                        (bool) User::find($provider->id)->is_active
                    );
                });
        });

        $expected = [false, true];
        $this->actingAs($admin)->putJson("/api/admin/providers/{$provider->id}/toggle-active")->assertOk();
        $this->actingAs($admin)->putJson("/api/admin/providers/{$provider->id}/toggle-active")->assertOk();

        $this->assertSame(2, $calls);
    }

    public function test_non_admin_cannot_toggle_active_status(): void
    {
        $member = $this->makeMember();
        $provider = $this->makeProvider('approved');
        $member->createToken('a');
        $provider->createToken('a');
        $memberAuth = $this->makeMember();
        $providerAuth = $this->makeProvider();

        $targets = ["/api/admin/members/{$member->id}/toggle-active", "/api/admin/providers/{$provider->id}/toggle-active"];

        foreach ($targets as $url) {
            $this->actingAs($memberAuth)->putJson($url)->assertStatus(403);
            $this->actingAs($providerAuth)->putJson($url)->assertStatus(403);
        }
        $this->app['auth']->forgetGuards();
        foreach ($targets as $url) {
            $this->putJson($url)->assertStatus(401);
        }

        $this->assertTrue((bool) $member->fresh()->is_active);
        $this->assertTrue((bool) $provider->fresh()->is_active);
        $this->assertSame(1, $member->tokens()->count());
        $this->assertSame(1, $provider->tokens()->count());

        // admin 可以
        $this->actingAs($this->makeAdmin())->putJson($targets[0])->assertOk();
        $this->actingAs($this->makeAdmin())->putJson($targets[1])->assertOk();
    }

    // ── approve ─────────────────────────────────────────────

    public function test_admin_approves_provider_verification(): void
    {
        $admin = $this->makeAdmin();
        $provider = $this->makeProvider(verificationStatus: 'pending');

        $this->actingAs($admin)
            ->putJson("/api/admin/verifications/{$provider->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('provider_profiles', [
            'user_id' => $provider->id,
            'verification_status' => 'approved',
        ]);
    }

    // ── 角色保護 ─────────────────────────────────────────────

    public function test_non_admin_is_forbidden(): void
    {
        $member = $this->makeMember();

        $this->actingAs($member)
            ->getJson('/api/admin/members')
            ->assertStatus(403);
    }
}
