<?php

namespace Tests\Feature;

use App\Models\MemberProfile;
use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin 查詢單一會員／教練端點（admin-auth 規格）。
 *
 * 回應曾包含 password_hash，一旦 admin token 外洩或 admin 帳號被盜用，
 * 攻擊者可取得雜湊進行離線破解；因此回應不得出現任何密碼雜湊，
 * 且只有 admin 角色可以呼叫。
 */
class AdminCheckUserTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINTS = [
        'member' => '/api/admin/check-member/',
        'provider' => '/api/admin/check-provider/',
    ];

    private function createAdmin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function createMemberWithProfile(): User
    {
        $member = User::factory()->create(['role' => 'member']);
        MemberProfile::create(['user_id' => $member->id]);

        return $member;
    }

    private function createProviderWithProfile(): User
    {
        $provider = User::factory()->create(['role' => 'provider']);
        ProviderProfile::create(['user_id' => $provider->id, 'business_name' => '測試潛水店']);

        return $provider;
    }

    private function createTargetByRole(string $role): User
    {
        return $role === 'member' ? $this->createMemberWithProfile() : $this->createProviderWithProfile();
    }

    public function test_admin_can_check_existing_member_and_provider(): void
    {
        $admin = $this->createAdmin();

        foreach (self::ENDPOINTS as $role => $endpoint) {
            $target = $this->createTargetByRole($role);

            $this->actingAs($admin)->getJson($endpoint.$target->id)
                ->assertStatus(200)
                ->assertJsonPath('status', true)
                ->assertJsonPath('data.id', $target->id)
                ->assertJsonPath('data.name', $target->name)
                ->assertJsonPath('data.email', $target->email)
                ->assertJsonPath('data.created_at', $target->created_at->format('Y-m-d H:i:s'))
                ->assertJsonPath('profile.user_id', $target->id);
        }
    }

    public function test_user_without_profile_returns_null_profile(): void
    {
        $admin = $this->createAdmin();

        foreach (self::ENDPOINTS as $role => $endpoint) {
            $target = User::factory()->create(['role' => $role]);

            // 確認前提成立：若 factory 或 model 事件自動建立 profile，此測試就測不到 null 分支
            $this->assertNull($role === 'member' ? $target->memberProfile : $target->providerProfile);

            $response = $this->actingAs($admin)->getJson($endpoint.$target->id)
                ->assertStatus(200)
                ->assertJsonPath('data.id', $target->id);

            // assertJsonPath('profile', null) 在 key 不存在時也會通過，因此明確檢查 key 存在且值為 null
            $this->assertArrayHasKey('profile', $response->json());
            $this->assertNull($response->json('profile'));
        }
    }

    public function test_response_does_not_expose_password_hash(): void
    {
        $admin = $this->createAdmin();

        foreach (self::ENDPOINTS as $role => $endpoint) {
            $target = $this->createTargetByRole($role);
            $hash = User::find($target->id)->getAuthPassword();

            // 雜湊為空字串時 assertStringNotContainsString 會必然成立，需先排除
            $this->assertIsString($hash);
            $this->assertNotSame('', $hash);

            $response = $this->actingAs($admin)->getJson($endpoint.$target->id)->assertStatus(200);

            $response->assertJsonMissingPath('data.password_hash');
            $response->assertJsonMissingPath('data.password');
            $this->assertStringNotContainsString($hash, $response->getContent());
        }
    }

    public function test_unknown_id_or_mismatched_role_returns_404(): void
    {
        $admin = $this->createAdmin();
        $member = $this->createMemberWithProfile();
        $provider = $this->createProviderWithProfile();

        $notFoundRequests = [
            self::ENDPOINTS['member'].'999999',
            self::ENDPOINTS['provider'].'999999',
            self::ENDPOINTS['member'].$provider->id,
            self::ENDPOINTS['provider'].$member->id,
        ];

        foreach ($notFoundRequests as $url) {
            $this->actingAs($admin)->getJson($url)
                ->assertStatus(404)
                ->assertJsonPath('status', false);
        }
    }

    public function test_non_admin_roles_are_rejected_with_403(): void
    {
        $member = $this->createMemberWithProfile();
        $provider = $this->createProviderWithProfile();

        foreach ([$member, $provider] as $caller) {
            foreach (self::ENDPOINTS as $endpoint) {
                $this->actingAs($caller)->getJson($endpoint.$member->id)
                    ->assertStatus(403)
                    ->assertJsonPath('status', false)
                    ->assertJsonMissingPath('data');
            }
        }
    }

    public function test_unauthenticated_request_is_rejected_with_401(): void
    {
        $member = $this->createMemberWithProfile();

        foreach (self::ENDPOINTS as $endpoint) {
            $this->getJson($endpoint.$member->id)->assertStatus(401);
        }
    }
}
