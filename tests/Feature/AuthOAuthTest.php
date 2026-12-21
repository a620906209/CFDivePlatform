<?php

namespace Tests\Feature;

use App\Models\MemberProfile;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const NONCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    // ── helpers ─────────────────────────────────────────────

    /**
     * 組一個假的 Google 使用者物件，餵給 mock 過的 Socialite。
     * 測試不應該真的打 Google API（會很慢、不穩定、還要真帳密），
     * 所以用 Mockery 把 Socialite 換成假的，並回傳這個假資料。
     *
     * $emailVerified 為 null 代表 Google 回傳的資料沒有 email_verified 欄位。
     * 同時帶上 refresh token 與 expiresIn，用來證明系統「拿到了也不保存」。
     */
    private function fakeGoogleUser(
        string $id,
        ?string $email,
        bool|string|null $emailVerified = true,
        string $name = 'Google Test User',
    ): SocialiteUser {
        $user = new SocialiteUser;
        $user->id = $id;
        $user->name = $name;
        $user->email = $email;
        $user->token = 'fake-access-token-'.$id;
        $user->refreshToken = 'fake-refresh-token-'.$id;
        $user->expiresIn = 3599;

        $raw = ['sub' => $id, 'email' => $email];
        if ($emailVerified !== null) {
            $raw['email_verified'] = $emailVerified;
        }
        $user->setRaw($raw);

        return $user;
    }

    /**
     * 模擬「已經呼叫過 redirect」之後的 session：state 與 nonce 都在。
     */
    private function startOAuthSession(string $state, ?string $nonce = self::NONCE): static
    {
        $session = ['oauth_state' => $state];
        if ($nonce !== null) {
            $session['oauth_nonce'] = $nonce;
        }

        return $this->withSession($session);
    }

    private function callbackWith(SocialiteUser $googleUser): TestResponse
    {
        Socialite::shouldReceive('driver->user')->andReturn($googleUser);

        return $this->startOAuthSession('state-1')->get('/api/auth/google/callback?state=state-1');
    }

    /**
     * 被動監聽快取寫入，回傳以 oauth_code: 開頭的鍵清單的參考。
     * 不用 Cache::spy()（會攔下真實寫入，後續 exchange 取不到代碼）；
     * 也不用 Event::fake()（會擋掉其他事件）。必須以參考捕捉才收集得到。
     *
     * @return array<int, string>
     */
    private function &listenLoginCodeWrites(): array
    {
        $written = [];
        Event::listen(KeyWritten::class, function (KeyWritten $e) use (&$written) {
            if (str_starts_with($e->key, 'oauth_code:')) {
                $written[] = $e->key;
            }
        });

        return $written;
    }

    private function configureGoogle(): void
    {
        config(['services.google' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'redirect' => 'http://localhost/api/auth/google/callback',
        ]]);
    }

    // ── state 缺失 / 不符 ────────────────────────────────────
    //
    // 「state」是 OAuth 流程裡用來防 CSRF 的一次性亂碼：後端發起登入時把它存進
    // session，Google callback 回來時要原樣帶回，兩邊對得上才繼續，對不上就視為
    // 攻擊／偽造請求，直接擋下、不跟 Google 要使用者資料。
    // 下面兩個測試就是在驗證「對不上的時候真的有擋下」這個安全底線。

    public function test_oauth_callback_without_state_redirects_to_error(): void
    {
        // shouldReceive('driver')->never()：斷言 Socialite::driver(...) 整個流程
        // 都「不應該被呼叫」。這是防回歸的關鍵——萬一未來有人改壞了驗證順序，
        // 導致系統在 state 比對「之前」就先去問 Google 拿使用者資料，這裡就會爆紅。
        Socialite::shouldReceive('driver')->never();

        $response = $this->get('/api/auth/google/callback');

        $response->assertRedirectContains('error=oauth_failed');
    }

    public function test_oauth_callback_with_wrong_state_redirects_to_error(): void
    {
        Socialite::shouldReceive('driver')->never();

        $response = $this->withSession(['oauth_state' => 'correct-state'])
            ->get('/api/auth/google/callback?state=wrong-state');

        $response->assertRedirectContains('error=oauth_failed');
    }

    // ── state 正確 ───────────────────────────────────────────

    public function test_oauth_callback_with_correct_state_completes_login(): void
    {
        // state 與 nonce 都對得上時，系統完成登入，但 URL 只帶一次性代碼，
        // 不再帶 Sanctum token（token 放在 URL 會進瀏覽器歷史與 log，S9）。
        Socialite::shouldReceive('driver->user')
            ->andReturn($this->fakeGoogleUser('google-state-ok', 'state-ok@example.com'));

        $response = $this->startOAuthSession('matching-state')
            ->get('/api/auth/google/callback?state=matching-state');

        $response->assertRedirectContains('/auth/callback#code=');
        $this->assertStringNotContainsString('token=', (string) $response->headers->get('Location'));
    }

    public function test_oauth_state_is_consumed_after_successful_callback(): void
    {
        // 驗證「state 是一次性的」：用過一次就該從 session 移除，
        // 避免同一組 state 被重放（replay attack）拿來再次完成登入。
        Socialite::shouldReceive('driver->user')
            ->andReturn($this->fakeGoogleUser('google-one-time', 'one-time@example.com'));

        // 第一次：state 正確，完成登入；session 中的 oauth_state 在驗證時被 pull() 消耗
        $this->startOAuthSession('one-time-state')
            ->get('/api/auth/google/callback?state=one-time-state')
            ->assertRedirectContains('#code=');

        // 第二次：再帶相同 state 呼叫，但 session 已無 oauth_state，視同 state 缺失
        $response = $this->get('/api/auth/google/callback?state=one-time-state');

        $response->assertRedirectContains('error=oauth_failed');
    }

    // ── email_verified（未驗證的 email 不能證明擁有該信箱）──────

    public function test_unverified_google_email_is_rejected(): void
    {
        $response = $this->callbackWith($this->fakeGoogleUser('g-unv', 'new@example.com', false));

        $response->assertRedirectContains('error=oauth_email_unverified');
        $this->assertStringNotContainsString('#code=', (string) $response->headers->get('Location'));
        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_missing_email_verified_field_is_rejected(): void
    {
        $response = $this->callbackWith($this->fakeGoogleUser('g-missing', 'new@example.com', null));

        $response->assertRedirectContains('error=oauth_email_unverified');
        $this->assertSame(0, User::count());
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_email_verified_as_string_is_rejected(): void
    {
        // 只接受 JSON 布林 true；字串 "true" 代表資料來源不如預期，寧可誤擋也不放行
        $response = $this->callbackWith($this->fakeGoogleUser('g-str', 'new@example.com', 'true'));

        $response->assertRedirectContains('error=oauth_email_unverified');
        $this->assertSame(0, User::count());
    }

    public function test_bound_account_with_unverified_email_is_rejected(): void
    {
        // email_verified 在查詢既有綁定之前檢查，已綁定的身分也不例外
        $member = User::factory()->create(['role' => 'member']);
        SocialAccount::create(['user_id' => $member->id, 'provider' => 'google', 'provider_id' => 'g-1']);

        $response = $this->callbackWith($this->fakeGoogleUser('g-1', $member->email, false));

        $response->assertRedirectContains('error=oauth_email_unverified');
        $this->assertStringNotContainsString('#code=', (string) $response->headers->get('Location'));
    }

    public function test_missing_google_email_redirects_to_failure_instead_of_500(): void
    {
        $response = $this->callbackWith($this->fakeGoogleUser('g-noemail', null));

        $response->assertStatus(302);
        $response->assertRedirectContains('error=oauth_failed');
        $this->assertSame(0, User::count());
        $this->assertSame(0, SocialAccount::count());
    }

    // ── 沿用既有綁定 ─────────────────────────────────────────

    public function test_bound_member_logs_in_again_without_new_rows(): void
    {
        $member = User::factory()->create(['role' => 'member']);
        SocialAccount::create(['user_id' => $member->id, 'provider' => 'google', 'provider_id' => 'g-1']);
        $written = &$this->listenLoginCodeWrites();

        $response = $this->callbackWith($this->fakeGoogleUser('g-1', $member->email));

        $response->assertRedirectContains('/auth/callback#code=');
        // 正向對照：證明監聽確實觀測得到代碼寫入，負向斷言不是因為觀測不到而假通過
        $this->assertCount(1, $written);
        $this->assertSame(1, User::count());
        $this->assertSame(1, SocialAccount::count());
        $this->assertSame($member->id, $this->exchangeAndFetchProfileId($response));
    }

    public function test_bound_member_with_changed_google_email_logs_in_as_same_user(): void
    {
        // 比對只依 Google id；email 改變不影響已綁定的身分
        $member = User::factory()->create(['role' => 'member', 'email' => 'old@example.com']);
        SocialAccount::create([
            'user_id' => $member->id, 'provider' => 'google', 'provider_id' => 'g-1', 'provider_email' => 'old@example.com',
        ]);

        $response = $this->callbackWith($this->fakeGoogleUser('g-1', 'changed@example.com'));

        $response->assertRedirectContains('#code=');
        $this->assertSame(1, User::count());
        $this->assertSame($member->id, $this->exchangeAndFetchProfileId($response));
    }

    public function test_bound_non_member_is_rejected_with_json_403(): void
    {
        $provider = User::factory()->create(['role' => 'provider']);
        SocialAccount::create(['user_id' => $provider->id, 'provider' => 'google', 'provider_id' => 'g-2']);

        $written = &$this->listenLoginCodeWrites();

        $response = $this->callbackWith($this->fakeGoogleUser('g-2', $provider->email));

        $response->assertStatus(403)->assertJson(['status' => false]);
        $this->assertSame([], $written);
    }

    public function test_bound_deactivated_member_is_redirected_with_error_and_no_login_code(): void
    {
        $member = User::factory()->create(['role' => 'member', 'is_active' => false]);
        SocialAccount::create(['user_id' => $member->id, 'provider' => 'google', 'provider_id' => 'g-off']);
        $written = &$this->listenLoginCodeWrites();
        $users = User::count();
        $accounts = SocialAccount::count();

        $response = $this->callbackWith($this->fakeGoogleUser('g-off', $member->email));

        $response->assertStatus(302);
        $response->assertRedirectContains('/login?error=account_disabled');
        $this->assertStringNotContainsString('#code=', (string) $response->headers->get('Location'));
        $this->assertSame([], $written);
        $this->assertSame(0, $member->tokens()->count());
        $this->assertSame($users, User::count());
        $this->assertSame($accounts, SocialAccount::count());
    }

    // ── 不自動綁定同 email 的既有帳號（S2 核心）────────────────
    //
    // 攻擊情境：攻擊者先用受害者的 email 註冊密碼帳號，等受害者之後用 Google 登入時，
    // 若系統自動綁定，攻擊者手上的密碼仍可登入同一帳號（pre-account takeover）。
    // 反過來，任何人只要控制一個同 email 的 Google 身分，也不該能接管既有帳號。

    /**
     * @return array<string, array{string}>
     */
    public static function existingRoleProvider(): array
    {
        return [
            'member' => ['member'],
            'provider' => ['provider'],
            'admin' => ['admin'],
        ];
    }

    #[DataProvider('existingRoleProvider')]
    public function test_existing_account_with_same_email_is_not_linked(string $role): void
    {
        $existing = User::factory()->create(['role' => $role, 'email' => 'victim@example.com']);

        $response = $this->callbackWith($this->fakeGoogleUser('g-3', 'victim@example.com'));

        $response->assertRedirectContains('error=oauth_email_exists');
        $this->assertStringNotContainsString('#code=', (string) $response->headers->get('Location'));
        $this->assertSame(0, SocialAccount::count());
        $this->assertSame(0, $existing->tokens()->count());
    }

    public function test_email_comparison_ignores_case_and_whitespace(): void
    {
        // 注意：SQLite 的比對區分大小寫，這裡證明的是「Google 端的值有被正規化」；
        // 既有帳號存有大寫 email 時的行為依 MySQL collation，需另外確認。
        User::factory()->create(['role' => 'member', 'email' => 'victim@example.com']);

        $response = $this->callbackWith($this->fakeGoogleUser('g-3', ' Victim@Example.COM '));

        $response->assertRedirectContains('error=oauth_email_exists');
        $this->assertSame(1, User::count());
    }

    // ── 建立新會員 ───────────────────────────────────────────

    public function test_first_google_login_creates_member_with_normalized_email(): void
    {
        $response = $this->callbackWith($this->fakeGoogleUser('g-4', ' New@Example.com '));

        $response->assertRedirectContains('/auth/callback#code=');
        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame('member', $user->role);
        $this->assertTrue((bool) $user->is_active);
        $this->assertSame(1, MemberProfile::where('user_id', $user->id)->count());
        $this->assertDatabaseHas('social_accounts', ['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-4']);
    }

    public function test_member_creation_rolls_back_when_profile_fails(): void
    {
        // 原本 MemberProfile 失敗時例外被吞掉，留下沒有 profile 的會員；現在三筆要一起成功或一起失敗
        MemberProfile::creating(fn () => throw new \RuntimeException('simulated failure'));

        $response = $this->callbackWith($this->fakeGoogleUser('g-5', 'rollback@example.com'));

        $response->assertRedirectContains('error=oauth_failed');
        $this->assertDatabaseMissing('users', ['email' => 'rollback@example.com']);
        $this->assertSame(0, SocialAccount::count());
    }

    // ── redirect 與 nonce ────────────────────────────────────

    public function test_redirect_with_valid_nonce_goes_to_google_without_offline_access(): void
    {
        $this->configureGoogle();

        $response = $this->get('/api/auth/google/redirect?nonce='.self::NONCE);

        $response->assertStatus(302);
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/', $location);
        $this->assertStringContainsString('state=', $location);
        $this->assertStringNotContainsString('access_type=offline', $location);
        $this->assertStringNotContainsString('prompt=consent', $location);
        $response->assertSessionHas('oauth_nonce', self::NONCE);
        $response->assertSessionHas('oauth_state');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidNonceProvider(): array
    {
        return [
            'missing' => [''],
            'too short' => ['?nonce=abc'],
            'uppercase' => ['?nonce='.strtoupper(self::NONCE)],
        ];
    }

    #[DataProvider('invalidNonceProvider')]
    public function test_redirect_without_valid_nonce_fails_before_starting_oauth(string $query): void
    {
        $this->configureGoogle();

        $response = $this->get('/api/auth/google/redirect'.$query);

        $response->assertRedirectContains('error=oauth_failed');
        $response->assertSessionMissing('oauth_state');
    }

    public function test_callback_without_nonce_fails_before_asking_google(): void
    {
        // nonce 綁定「發起登入的那個瀏覽器分頁」；沒有 nonce 就無法防 login CSRF，
        // 因此要在向 Google 取資料、寫入任何資料之前就擋下
        Socialite::shouldReceive('driver')->never();

        $response = $this->startOAuthSession('state-1', null)
            ->get('/api/auth/google/callback?state=state-1');

        $response->assertRedirectContains('error=oauth_failed');
        $this->assertStringNotContainsString('#code=', (string) $response->headers->get('Location'));
        $this->assertSame(0, User::count());
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_callback_success_does_not_create_token_yet(): void
    {
        // token 延後到 exchange 才建立：代碼沒被換走時，DB 不會留下孤兒 token
        $member = User::factory()->create(['role' => 'member']);
        SocialAccount::create(['user_id' => $member->id, 'provider' => 'google', 'provider_id' => 'g-1']);

        $this->callbackWith($this->fakeGoogleUser('g-1', $member->email))
            ->assertRedirectContains('#code=');

        $this->assertSame(0, $member->tokens()->count());
    }

    // ── 不保存 Google token（S10）──────────────────────────────

    public function test_new_social_account_does_not_store_google_tokens(): void
    {
        $this->callbackWith($this->fakeGoogleUser('g-6', 'tokens@example.com'))
            ->assertRedirectContains('#code=');

        $account = SocialAccount::where('provider_id', 'g-6')->firstOrFail();
        $this->assertNull($account->getRawOriginal('access_token'));
        $this->assertNull($account->getRawOriginal('refresh_token'));
        $this->assertNull($account->getRawOriginal('expires_in'));
    }

    // ── helpers（需要 exchange）───────────────────────────────

    private function exchangeAndFetchProfileId(TestResponse $callbackResponse): int
    {
        $location = (string) $callbackResponse->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_FRAGMENT), $fragment);

        $token = $this->postJson('/api/auth/google/exchange', ['code' => $fragment['code'], 'nonce' => self::NONCE])
            ->assertOk()
            ->json('data.token');

        return (int) $this->withToken($token)->getJson('/api/member/profile')->assertOk()->json('data.id');
    }
}
