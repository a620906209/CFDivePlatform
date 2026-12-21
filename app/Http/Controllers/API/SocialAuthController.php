<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\GoogleTokenExchangeRequest;
use App\Models\MemberProfile;
use App\Models\SocialAccount;
use App\Models\User;
use App\Traits\NormalizesEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;

class SocialAuthController extends Controller
{
    use NormalizesEmail;

    private const LOGIN_CODE_TTL_SECONDS = 60;

    /**
     * 重定向到 Google 登入頁面
     */
    public function redirectToGoogle(Request $request): SymfonyRedirectResponse
    {
        // nonce 由前端產生並存在發起登入的分頁，callback 產生的代碼只能搭配同一個 nonce 換 token，
        // 攻擊者自己登入拿到的代碼無法在受害者的瀏覽器使用（login CSRF）
        $nonce = $request->query('nonce');
        if (! is_string($nonce) || preg_match('/^[0-9a-f]{64}$/', $nonce) !== 1) {
            return $this->redirectToLoginWithError('oauth_failed');
        }

        $state = bin2hex(random_bytes(32));
        session()->put('oauth_state', $state);
        session()->put('oauth_nonce', $nonce);

        // 不申請 offline／consent：系統不使用 Google token，就不該取得長期有效的 refresh token
        $redirect = Socialite::driver('google')
            ->scopes(['openid', 'profile', 'email'])
            ->with(['state' => $state])
            ->redirect();

        // Socialite 在 redirect() 內自己寫了一個 random state 進 session('state')。
        // 用我們的 state 覆蓋，確保 user() 的內建驗證與 URL 中的 state 一致。
        session()->put('state', $state);

        return $redirect;
    }

    /**
     * 處理 Google 回調
     */
    public function handleGoogleCallback(Request $request): RedirectResponse|JsonResponse
    {
        $requestState = $request->input('state');
        $sessionState = session()->pull('oauth_state');

        if (! is_string($requestState) || ! is_string($sessionState) || ! hash_equals($sessionState, $requestState)) {
            return $this->redirectToLoginWithError('oauth_failed');
        }

        // 沒有 nonce 就無法把登入結果綁定到發起登入的分頁，必須在向 Google 取資料、寫入任何資料之前擋下
        $nonce = session()->pull('oauth_nonce');
        if (! is_string($nonce) || $nonce === '') {
            return $this->redirectToLoginWithError('oauth_failed');
        }

        try {
            // 獲取 Google 用戶資訊（Socialite 內建 state 驗證此時也會通過）
            $googleUser = Socialite::driver('google')->user();

            // 未驗證的 email 不能證明對方擁有該信箱；只接受布林 true，其他型別或缺欄位一律拒絕
            $raw = $googleUser instanceof AbstractUser ? $googleUser->getRaw() : [];
            if (($raw['email_verified'] ?? null) !== true) {
                return $this->redirectToLoginWithError('oauth_email_unverified');
            }

            $rawEmail = $googleUser->getEmail();
            if (! is_string($rawEmail) || trim($rawEmail) === '') {
                return $this->redirectToLoginWithError('oauth_failed');
            }
            $email = $this->normalizeEmail($rawEmail);
            $googleId = (string) $googleUser->getId();

            $socialAccount = SocialAccount::where('provider', 'google')
                ->where('provider_id', $googleId)
                ->first();

            if ($socialAccount) {
                $user = $socialAccount->user;
                if ($user === null) {
                    return $this->redirectToLoginWithError('oauth_failed');
                }

                if ($user->role !== 'member') {
                    return response()->json([
                        'status' => false,
                        'message' => '只有會員可以使用 Google 登入',
                    ], 403);
                }

                // 在產生登入代碼之前擋下：停用的會員不該有可兌換的代碼
                if (! $user->is_active) {
                    return $this->redirectToLoginWithError('account_disabled');
                }
            } elseif (User::where('email', $email)->exists()) {
                // 不自動綁定：否則先以受害者 email 註冊密碼帳號的人，可在受害者改用 Google 登入後持續存取同一帳號
                return $this->redirectToLoginWithError('oauth_email_exists');
            } else {
                $user = $this->createMemberFromGoogle($googleId, $googleUser->getName(), $email);
            }

            $code = bin2hex(random_bytes(32));
            Cache::put(
                $this->loginCodeCacheKey($code),
                ['user_id' => $user->id, 'nonce' => $nonce],
                self::LOGIN_CODE_TTL_SECONDS,
            );

            return redirect(config('app.frontend_url').'/auth/callback#code='.$code);
        } catch (\Exception $e) {
            // 例外訊息可能含 SQL 與 email，只記類別
            Log::warning('Google OAuth callback failed', ['exception' => $e::class]);

            return $this->redirectToLoginWithError('oauth_failed');
        }
    }

    /**
     * 以 callback 發出的一次性代碼與發起登入時的 nonce 換取 Sanctum token
     */
    public function exchangeGoogleCode(GoogleTokenExchangeRequest $request): JsonResponse
    {
        // 先取出並刪除：不論 nonce 是否相符，代碼都只能嘗試一次
        $payload = Cache::pull($this->loginCodeCacheKey((string) $request->validated('code')));

        if (
            ! is_array($payload)
            || ! is_int($payload['user_id'] ?? null)
            || ! is_string($payload['nonce'] ?? null)
            || ! hash_equals($payload['nonce'], (string) $request->validated('nonce'))
        ) {
            return $this->invalidLoginCodeResponse();
        }

        $user = User::find($payload['user_id']);
        if ($user === null || $user->role !== 'member' || ! $user->is_active) {
            return $this->invalidLoginCodeResponse();
        }

        return response()->json([
            'status' => true,
            'data' => ['token' => $user->createToken('google-auth')->plainTextToken],
        ]);
    }

    private function createMemberFromGoogle(string $googleId, ?string $name, string $email): User
    {
        return DB::transaction(function () use ($googleId, $name, $email) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make(Str::random(24)),
                'role' => 'member', // 強制為會員角色
                'is_active' => true,
            ]);

            MemberProfile::create(['user_id' => $user->id]);

            SocialAccount::create([
                'user_id' => $user->id,
                'provider' => 'google',
                'provider_id' => $googleId,
                'provider_email' => $email,
            ]);

            return $user;
        });
    }

    /**
     * cache key 只放代碼的雜湊值，cache 內容外洩時拿不到可用的代碼
     */
    private function loginCodeCacheKey(string $code): string
    {
        return 'oauth_code:'.hash('sha256', $code);
    }

    private function invalidLoginCodeResponse(): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => '登入代碼無效或已過期',
        ], 401);
    }

    private function redirectToLoginWithError(string $error): RedirectResponse
    {
        return redirect(config('app.frontend_url').'/login?error='.$error);
    }
}
