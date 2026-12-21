<?php

namespace Tests\Feature;

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

/**
 * callback 只發一次性代碼，前端要以「代碼 + 發起登入時的 nonce」換 token。
 * 這組測試確保代碼不能被重放、不能搭配別的 nonce（login CSRF）、過期即失效，
 * 而且發出的 token 永遠屬於代碼對應的會員，與呼叫者是誰無關。
 */
class GoogleTokenExchangeTest extends TestCase
{
    use RefreshDatabase;

    private const NONCE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const INVALID_MESSAGE = '登入代碼無效或已過期';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member = User::factory()->create(['role' => 'member']);
        SocialAccount::create(['user_id' => $this->member->id, 'provider' => 'google', 'provider_id' => 'g-ex']);
    }

    /**
     * 走一次真正的 callback，從導向 URL 的 fragment 取出代碼
     */
    private function issueCode(): string
    {
        $googleUser = new SocialiteUser;
        $googleUser->id = 'g-ex';
        $googleUser->email = $this->member->email;
        $googleUser->setRaw(['email_verified' => true]);
        Socialite::shouldReceive('driver->user')->andReturn($googleUser);

        $location = (string) $this->withSession(['oauth_state' => 's', 'oauth_nonce' => self::NONCE])
            ->get('/api/auth/google/callback?state=s')
            ->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_FRAGMENT), $fragment);
        $this->assertIsString($fragment['code'] ?? null, 'callback 應導向帶 #code= 的 URL');

        return $fragment['code'];
    }

    /**
     * @param  array<string, string>  $body
     * @return TestResponse<JsonResponse>
     */
    private function exchange(array $body): TestResponse
    {
        return $this->postJson('/api/auth/google/exchange', $body);
    }

    private function assertInvalidCode(TestResponse $response): void
    {
        $response->assertStatus(401)->assertExactJson(['status' => false, 'message' => self::INVALID_MESSAGE]);
    }

    public function test_correct_code_and_nonce_returns_usable_member_token(): void
    {
        $code = $this->issueCode();

        $token = $this->exchange(['code' => $code, 'nonce' => self::NONCE])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->json('data.token');

        $this->assertSame(1, $this->member->tokens()->count());
        $this->withToken($token)->getJson('/api/member/profile')
            ->assertOk()
            ->assertJsonPath('data.id', $this->member->id);
    }

    public function test_code_can_only_be_used_once(): void
    {
        $code = $this->issueCode();
        $this->exchange(['code' => $code, 'nonce' => self::NONCE])->assertOk();

        $this->assertInvalidCode($this->exchange(['code' => $code, 'nonce' => self::NONCE]));
        $this->assertSame(1, $this->member->tokens()->count());
    }

    public function test_wrong_nonce_is_rejected_and_burns_the_code(): void
    {
        // login CSRF：攻擊者把自己的代碼塞給受害者，受害者瀏覽器的 nonce 對不上
        $code = $this->issueCode();

        $this->assertInvalidCode($this->exchange(['code' => $code, 'nonce' => str_repeat('c', 64)]));
        // 代碼在第一次嘗試時就失效，不能拿同一個代碼繼續猜 nonce
        $this->assertInvalidCode($this->exchange(['code' => $code, 'nonce' => self::NONCE]));
        $this->assertSame(0, $this->member->tokens()->count());
    }

    public function test_expired_code_is_rejected(): void
    {
        $code = $this->issueCode();
        $this->travel(61)->seconds();

        $this->assertInvalidCode($this->exchange(['code' => $code, 'nonce' => self::NONCE]));
        $this->assertSame(0, $this->member->tokens()->count());
    }

    public function test_code_is_rejected_when_user_was_deleted(): void
    {
        $code = $this->issueCode();
        $this->member->delete();

        $this->assertInvalidCode($this->exchange(['code' => $code, 'nonce' => self::NONCE]));
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_code_is_rejected_when_user_is_no_longer_member(): void
    {
        $code = $this->issueCode();
        $this->member->update(['role' => 'provider']);

        $this->assertInvalidCode($this->exchange(['code' => $code, 'nonce' => self::NONCE]));
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_code_is_rejected_when_user_was_deactivated(): void
    {
        $code = $this->issueCode();
        $this->member->update(['is_active' => false]);

        $this->assertInvalidCode($this->exchange(['code' => $code, 'nonce' => self::NONCE]));
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_missing_fields_return_422_in_project_format(): void
    {
        $this->exchange(['nonce' => self::NONCE])
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonValidationErrors(['code']);

        $this->exchange(['code' => 'abc'])
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonValidationErrors(['nonce']);
    }

    public function test_invalid_code_is_rejected_for_every_caller_role(): void
    {
        $callers = [
            'guest' => null,
            'member' => User::factory()->create(['role' => 'member']),
            'provider' => User::factory()->create(['role' => 'provider']),
            'admin' => User::factory()->create(['role' => 'admin']),
        ];

        foreach ($callers as $role => $caller) {
            $request = $caller ? $this->withToken($caller->createToken('t')->plainTextToken) : $this;
            $response = $request->postJson('/api/auth/google/exchange', ['code' => 'nope-'.$role, 'nonce' => self::NONCE]);
            $this->assertSame(401, $response->status(), "caller {$role} should get 401");
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_issued_token_belongs_to_code_owner_not_caller(): void
    {
        // 端點不看呼叫者身分；provider 帶著自己的 token 呼叫，也只會拿到代碼對應會員的 token
        $provider = User::factory()->create(['role' => 'provider']);
        $code = $this->issueCode();

        $token = $this->withToken($provider->createToken('t')->plainTextToken)
            ->postJson('/api/auth/google/exchange', ['code' => $code, 'nonce' => self::NONCE])
            ->assertOk()
            ->json('data.token');

        $issued = PersonalAccessToken::findToken($token);
        $this->assertNotNull($issued);
        $this->assertSame($this->member->id, (int) $issued->tokenable_id);
    }

    public function test_exchange_is_rate_limited(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->exchange(['code' => "c{$i}", 'nonce' => self::NONCE])->assertStatus(401);
        }

        $this->exchange(['code' => 'c11', 'nonce' => self::NONCE])->assertStatus(429);
    }

    public function test_exchange_rate_limit_is_separate_from_login_rate_limit(): void
    {
        // 數字型 throttle 的 key 只有 domain + IP；沒有 prefix 時，一般登入會用掉 Google 登入的額度
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/member/login', ['email' => "nobody{$i}@example.com", 'password' => 'wrong-password']);
        }
        $this->postJson('/api/member/login', ['email' => 'nobody@example.com', 'password' => 'x'])->assertStatus(429);

        $this->exchange(['code' => 'after-login', 'nonce' => self::NONCE])->assertStatus(401);
    }
}
