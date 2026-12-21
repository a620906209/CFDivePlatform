<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\ScheduleStatus;
use App\Models\Booking;
use App\Models\BookingMessage;
use App\Models\CourseSchedule;
use App\Models\DivingOffer;
use App\Models\Review;
use App\Models\User;
use App\Services\AccountStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * 停用帳號（account-deactivation 規格）。
 *
 * is_active=false 若只擋密碼登入，已發出的 token、refresh、共用路由與
 * 廣播授權都會繼續生效，停權形同虛設。這裡以舊 token 實際打各類端點，
 * 證明 `active` middleware 是單一判斷點。
 */
class AccountDeactivationTest extends TestCase
{
    use RefreshDatabase;

    private const DISABLED_MESSAGE = '帳號已被停用';

    // ── helpers ─────────────────────────────────────────────

    private function makeUser(string $role, bool $isActive = true): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => $isActive]);
    }

    /** @return array{0: User, 1: string} */
    private function userWithToken(string $role, bool $isActive = true): array
    {
        $user = $this->makeUser($role, $isActive);

        return [$user, $user->createToken('auth_token')->plainTextToken];
    }

    /** 建立 member + provider 之間的 confirmed 預約 */
    private function makeConfirmedBooking(User $member, User $provider): Booking
    {
        $offer = DivingOffer::create([
            'provider_id' => $provider->id,
            'title'       => 'Deactivation Course',
            'location'    => 'Test',
            'spot'        => 'Test Spot',
            'price'       => 1000,
            'region'      => '南部',
            'rating'      => 0,
            'reviews'     => 0,
        ]);

        $schedule = CourseSchedule::create([
            'diving_offer_id'      => $offer->id,
            'provider_id'          => $provider->id,
            'scheduled_date'       => now()->addDays(7)->toDateString(),
            'start_time'           => '09:00',
            'max_participants'     => 4,
            'current_participants' => 1,
            'status'               => ScheduleStatus::Open,
        ]);

        return Booking::create([
            'schedule_id'  => $schedule->id,
            'member_id'    => $member->id,
            'participants' => 1,
            'total_price'  => 1000,
            'status'       => BookingStatus::Confirmed,
        ]);
    }

    public static function roleProvider(): array
    {
        return [
            'member'   => ['member'],
            'provider' => ['provider'],
            'admin'    => ['admin'],
        ];
    }

    // ── 1. 角色群組：以舊 token 存取自己的路由 ───────────────

    #[DataProvider('roleProvider')]
    public function test_deactivated_user_old_token_is_rejected_on_own_role_routes(string $role): void
    {
        [$user, $token] = $this->userWithToken($role);
        $user->update(['is_active' => false]);

        $this->withToken($token)->getJson("/api/{$role}/profile")
            ->assertStatus(403)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', self::DISABLED_MESSAGE);
    }

    public function test_unauthenticated_request_to_role_routes_stays_401(): void
    {
        foreach (['member', 'provider', 'admin'] as $role) {
            $this->getJson("/api/{$role}/profile")->assertStatus(401);
        }
    }

    // ── 2. refresh ───────────────────────────────────────────

    #[DataProvider('roleProvider')]
    public function test_deactivated_user_cannot_refresh(string $role): void
    {
        [$user, $token] = $this->userWithToken($role);
        $user->update(['is_active' => false]);
        $before = PersonalAccessToken::count();

        $this->withToken($token)->postJson("/api/{$role}/refresh")
            ->assertStatus(403)
            ->assertJsonPath('message', self::DISABLED_MESSAGE);

        $this->assertSame($before, PersonalAccessToken::count());
    }

    // ── 3. 共用路由 ──────────────────────────────────────────

    #[DataProvider('memberAndProviderProvider')]
    public function test_deactivated_user_is_rejected_on_shared_routes(string $role): void
    {
        [$user, $token] = $this->userWithToken($role);
        $user->update(['is_active' => false]);

        foreach (['/api/notifications', '/api/notifications/unread-count', '/api/bookings/messages/unread-counts'] as $url) {
            $this->withToken($token)->getJson($url)
                ->assertStatus(403)
                ->assertJsonPath('message', self::DISABLED_MESSAGE);
        }
    }

    public static function memberAndProviderProvider(): array
    {
        return [
            'member'   => ['member'],
            'provider' => ['provider'],
        ];
    }

    public function test_deactivated_participant_cannot_list_or_send_messages(): void
    {
        $member   = $this->makeUser('member');
        $provider = $this->makeUser('provider');
        $booking  = $this->makeConfirmedBooking($member, $provider);
        $token    = $member->createToken('auth_token')->plainTextToken;
        $member->update(['is_active' => false]);

        $this->withToken($token)->getJson("/api/bookings/{$booking->id}/messages")
            ->assertStatus(403)
            ->assertJsonPath('message', self::DISABLED_MESSAGE);

        $before = BookingMessage::count();
        $this->withToken($token)
            ->postJson("/api/bookings/{$booking->id}/messages", ['type' => 'text', 'content' => 'hello'])
            ->assertStatus(403)
            ->assertJsonPath('message', self::DISABLED_MESSAGE);
        $this->assertSame($before, BookingMessage::count());
    }

    // ── 4. 廣播授權 ──────────────────────────────────────────

    public function test_deactivated_user_cannot_authorize_broadcast_channel(): void
    {
        [$user, $token] = $this->userWithToken('member');
        $user->update(['is_active' => false]);

        $this->withToken($token)->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => "private-App.Models.User.{$user->id}",
        ])->assertStatus(403)->assertJsonPath('message', self::DISABLED_MESSAGE);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => 'private-App.Models.User.1',
        ])->assertStatus(401);
    }

    // ── 5. 其他已登入端點 ────────────────────────────────────

    public function test_deactivated_user_is_rejected_on_user_logout_and_helpful(): void
    {
        $author = $this->makeUser('member');
        $voter  = $this->makeUser('member');
        $offer  = DivingOffer::create([
            'provider_id' => null, 'title' => 'Plain', 'location' => 'T', 'spot' => 'S',
            'price' => 1000, 'region' => '南部', 'rating' => 0, 'reviews' => 0,
        ]);
        $review = Review::create([
            'diving_offer_id' => $offer->id, 'member_id' => $author->id, 'rating' => 5, 'comment' => 'ok',
        ]);
        $token = $voter->createToken('auth_token')->plainTextToken;
        $voter->update(['is_active' => false]);
        $votes = DB::table('review_votes')->count();

        $this->withToken($token)->getJson('/api/user')->assertStatus(403)->assertJsonPath('message', self::DISABLED_MESSAGE);
        $this->withToken($token)->postJson('/api/logout')->assertStatus(403)->assertJsonPath('message', self::DISABLED_MESSAGE);
        $this->withToken($token)->postJson("/api/reviews/{$review->id}/helpful")
            ->assertStatus(403)->assertJsonPath('message', self::DISABLED_MESSAGE);

        $this->assertSame($votes, DB::table('review_votes')->count());
    }

    #[DataProvider('roleProvider')]
    public function test_deactivated_user_cannot_logout_or_change_password_via_role_routes(string $role): void
    {
        [$user, $token] = $this->userWithToken($role);
        $hash = $user->password;
        $user->update(['is_active' => false]);

        $this->withToken($token)->postJson("/api/{$role}/logout")
            ->assertStatus(403)->assertJsonPath('message', self::DISABLED_MESSAGE);

        $this->withToken($token)->putJson("/api/{$role}/change-password", [
            'current_password'      => 'password',
            'password'              => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertStatus(403)->assertJsonPath('message', self::DISABLED_MESSAGE);

        $this->assertSame($hash, $user->fresh()->password);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    // ── 6. 呼叫其他角色的路由 ────────────────────────────────

    public function test_deactivated_provider_calling_member_route_gets_disabled_message(): void
    {
        [$provider, $token] = $this->userWithToken('provider');
        $provider->update(['is_active' => false]);

        $this->withToken($token)->getJson('/api/member/profile')
            ->assertStatus(403)
            ->assertJsonPath('message', self::DISABLED_MESSAGE);
    }

    // ── 7. 重新啟用 / 啟用中不受影響 ─────────────────────────

    #[DataProvider('roleProvider')]
    public function test_reactivated_user_old_token_works_again(string $role): void
    {
        [$user, $token] = $this->userWithToken($role);

        $user->update(['is_active' => false]);
        $this->withToken($token)->getJson("/api/{$role}/profile")->assertStatus(403);

        $user->update(['is_active' => true]);
        // 同一個測試內 guard 會快取上一次請求的使用者
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("/api/{$role}/profile")->assertOk();
    }

    #[DataProvider('roleProvider')]
    public function test_active_user_is_unaffected(string $role): void
    {
        [, $token] = $this->userWithToken($role);

        $this->withToken($token)->getJson("/api/{$role}/profile")->assertOk();
        $this->withToken($token)->getJson('/api/user')->assertOk();
    }

    // ── 8. 在途請求取得的 token ──────────────────────────────

    #[DataProvider('roleProvider')]
    public function test_token_created_after_deactivation_is_still_rejected(string $role): void
    {
        $user = $this->makeUser($role);
        $user->update(['is_active' => false]);

        // 模擬停用前已通過檢查的 refresh 在停用後才建立 token
        $token = $user->createToken('auth_token')->plainTextToken;

        $this->withToken($token)->getJson("/api/{$role}/profile")
            ->assertStatus(403)
            ->assertJsonPath('message', self::DISABLED_MESSAGE);
    }

    // ── 9. 停用時撤銷全部 token（經由 admin toggle 端點） ────

    public function test_deactivating_member_revokes_all_its_tokens_only(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser('member');
        $other  = $this->makeUser('member');
        $target->createToken('a');
        $target->createToken('b');
        $other->createToken('a');

        $this->actingAs($admin)->putJson("/api/admin/members/{$target->id}/toggle-active")
            ->assertOk()->assertJsonPath('data.is_active', false);

        $this->assertSame(0, $target->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_deactivating_provider_makes_old_token_unauthenticated(): void
    {
        $admin = $this->makeUser('admin');
        [$provider, $token] = $this->userWithToken('provider');

        $this->actingAs($admin)->putJson("/api/admin/providers/{$provider->id}/toggle-active")->assertOk();

        // 這個測試以 actingAs 切換身分，需清掉已快取的 guard 使用者才能驗證 token 本身
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/provider/profile')->assertStatus(401);
    }

    public function test_reactivation_does_not_issue_token_and_login_works(): void
    {
        $admin  = $this->makeUser('admin');
        $member = $this->makeUser('member', false);

        $this->actingAs($admin)->putJson("/api/admin/members/{$member->id}/toggle-active")
            ->assertOk()->assertJsonPath('data.is_active', true);

        $this->assertSame(0, $member->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/member/login', ['email' => $member->email, 'password' => 'password'])
            ->assertOk();
    }

    public function test_token_revocation_failure_rolls_back_deactivation(): void
    {
        $admin  = $this->makeUser('admin');
        $member = $this->makeUser('member');
        $member->createToken('a');

        $this->partialMock(AccountStatusService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()
                ->shouldReceive('revokeTokens')
                ->andThrow(new RuntimeException('boom'));
        });

        $this->actingAs($admin)->putJson("/api/admin/members/{$member->id}/toggle-active")
            ->assertStatus(500);

        $this->assertTrue((bool) $member->fresh()->is_active);
        $this->assertSame(1, $member->tokens()->count());
    }
}
