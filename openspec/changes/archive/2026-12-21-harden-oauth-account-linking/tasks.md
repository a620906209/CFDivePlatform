# Tasks

測試一律在 `cfdive-test-gd` 容器內執行（見 CLAUDE.md「驗證指令」）。`tests/Feature/AuthOAuthTest.php` 以下簡稱 `AuthOAuthTest`。

## 1. 測試基礎與既有測試調整

- [x] 1.1 [整合測試] `AuthOAuthTest::fakeGoogleUser()`：新增參數 `bool|string|null $emailVerified = true`，以 `setRaw(['email_verified' => ...])` 設定（`null` 代表不放這個欄位）；同時設定 `refreshToken`、`expiresIn`，供 4.x 驗證「不保存 token」。另新增 helper `startOAuthSession(string $state, ?string $nonce)`，產生 `withSession(['oauth_state' => ..., 'oauth_nonce' => ...])`。確認方式：既有 4 個測試在改用 helper 後仍可執行
- [x] 1.2 [整合測試] 對應 auth-test-coverage Scenario「State 正確時完成 OAuth 登入」：`test_oauth_callback_with_correct_state_completes_login` 與 `test_oauth_state_is_consumed_after_successful_callback` 改為帶 nonce 的 session，斷言 redirect 含 `/auth/callback#code=`、不含 `token=`。在第 3 組實作前執行，這兩個測試必須失敗
- [x] 1.3 [整合測試] 對應 auth-test-coverage Scenario「State 缺失…」「State 不符…」「State 成功驗證後從 session 消耗」：確認既有斷言不變並通過（迴歸）

## 2. Google 身分對應本地帳號（oauth-account-linking）

- [x] 2.1 [後端] `app/Http/Controllers/API/SocialAuthController.php` 的 `handleGoogleCallback()`：
  - `use NormalizesEmail`，email 以正規化後的值比對與儲存（design D3）。
  - 依 design D1 的順序改寫：`email_verified` 以 `getRaw()['email_verified'] === true` 判斷（design D2）；同 email 的既有帳號一律導向 `/login?error=oauth_email_exists`，刪除自動綁定。
  - 已綁定且角色不是 member 時，維持現有的 403 JSON。
  - `email_verified` 通過後，email 為 null 或空字串時導向 `oauth_failed`，再呼叫 `normalizeEmail`（避免 `TypeError` 變成 500，design D1 步驟 2）。
- [x] 2.2 [後端] `handleGoogleCallback()` 的建立新會員分支：`User`、`MemberProfile`、`SocialAccount` 三筆寫入包進 `DB::transaction()`，刪除吞掉例外的內層 try／catch；外層 catch 只 `Log::warning` 例外類別（design D4）
- [x] 2.3 [整合測試] 對應 Scenario「email_verified 為 false」「缺少 email_verified 欄位」「已綁定的帳號但 email 未驗證」：
  - 三種情況都斷言導向含 `error=oauth_email_unverified`、不含 `#code=`。
  - `users`、`social_accounts` 筆數不變。
  - 另測 `email_verified` 為字串 `"true"` 時同樣被拒（design D2 的嚴格比對）。
- [x] 2.3a [整合測試] 對應 Scenario「Google 沒有回傳 email」：`email_verified` 為 true、email 為 null → 302 導向含 `error=oauth_failed`（不是 500），`users`、`social_accounts` 筆數不變
- [x] 2.4 [整合測試] 對應 Scenario「已綁定的會員再次登入」「Google email 已變更但 id 相同」：斷言導向含 `#code=`，`users`、`social_accounts` 筆數不變，且登入的是原本的使用者（以第 3 組的 exchange 換出 token，呼叫 `GET /api/member/profile` 比對 id）
- [x] 2.5 [整合測試] 對應 Scenario「已綁定的使用者不是會員」：provider 綁定的 Google id → 403，JSON `status` 為 false，回應不是 redirect
- [x] 2.6 [整合測試] 對應 Scenario「同 email 的密碼會員帳號」「同 email 的 provider 帳號」「同 email 的 admin 帳號」：
  - 三種角色都斷言導向含 `error=oauth_email_exists`。
  - `social_accounts` 筆數不變，該使用者的 `tokens()->count()` 不變。
  - 這是 S2 的核心測試：在 2.1 之前執行時，member 情境必須失敗。
- [x] 2.7 [整合測試] 對應 Scenario「大小寫與空白不同的 email 視為相同」：既有會員 `victim@example.com`，Google email 為 ` Victim@Example.COM ` → `oauth_email_exists`，`users` 筆數不變。回報時註明：SQLite 區分大小寫，MySQL 上的比對行為需另外確認（design D3）
- [x] 2.8 [整合測試] 對應 Scenario「首次以 Google 登入」：Google email ` New@Example.com ` → `users` 新增 `new@example.com`、role `member`、`is_active` true；`member_profiles`、`social_accounts`（`provider_id`）各一筆，且指向該使用者；導向含 `#code=`
- [x] 2.9 [整合測試] 對應 Scenario「建立會員資料失敗時整筆回滾」：測試內以 `MemberProfile::creating(fn () => throw new \RuntimeException())` 讓寫入失敗 → 導向含 `error=oauth_failed`，`users` 沒有該 email，`social_accounts` 筆數不變

## 3. 一次性代碼與 nonce（oauth-token-exchange）

- [x] 3.1 [後端] `SocialAuthController::redirectToGoogle(Request $request)`：
  - 驗證 query `nonce` 符合 `^[0-9a-f]{64}$`，不符時導向 `/login?error=oauth_failed`，且不寫入 state。
  - 符合時存入 `session('oauth_nonce')`（design D6）。
- [x] 3.2 [後端] `handleGoogleCallback()` 成功路徑：
  - 在 state 驗證通過後、呼叫 `Socialite::driver('google')->user()` 之前，以 `session()->pull('oauth_nonce')` 取 nonce；沒有 nonce 時直接導向 `oauth_failed`，不呼叫 Socialite、不寫入任何資料（design D1 步驟 0）。
  - 產生 `bin2hex(random_bytes(32))` 代碼，`Cache::put('oauth_code:'.hash('sha256', $code), ['user_id' => ..., 'nonce' => ...], 60)`。
  - `Cache::put` 放在外層 try／catch 內，失敗時導向 `oauth_failed`。
  - 導向 `/auth/callback#code=`。
  - 刪除原本的 `createToken`（design D5）。
- [x] 3.3 [後端] 新增 `app/Http/Requests/GoogleTokenExchangeRequest.php`：`code`、`nonce` 皆為 `required|string|max:128`，覆寫 `failedValidation` 回應 422 `{ status: false, message, errors }`（design D7）
- [x] 3.4 [後端] 新增 `SocialAuthController::exchangeGoogleCode(GoogleTokenExchangeRequest $request)`：
  - 先 `Cache::pull`；值不是陣列、缺 `user_id` 或 `nonce`、或 `nonce` 不是字串時直接 401，再以 `hash_equals` 比對 nonce（design D5）。
  - 重新查詢使用者，確認存在且角色為 member（任一不符都走 401），然後 `createToken('google-auth')`，回應 200 `{ status: true, data: { token } }`。
  - 其餘情況一律回應 401 `{ status: false, message: "登入代碼無效或已過期" }`（design D5）。
- [x] 3.5 [後端] `routes/api.php`：在 Google OAuth 路由旁新增 `POST /auth/google/exchange`，掛 `throttle:10,1,oauth-exchange`（加 prefix，不與登入端點共用頻率桶），不放在 `StartSession` 群組內，也不掛 `auth:sanctum` 或角色 middleware（design D7）
- [x] 3.6 [整合測試] 對應 Scenario「帶合法 nonce 發起登入」「缺少 nonce」「nonce 格式不符」：
  - 以 `Socialite::shouldReceive('driver->scopes->with->redirect')` 模擬，或直接檢查 redirect URL。
  - 合法 nonce → 302 導向 Google，session 有 `oauth_nonce` 與 `oauth_state`。
  - 缺少 nonce 或 `nonce=abc` → 導向含 `error=oauth_failed`，session 沒有 `oauth_state`。
- [x] 3.7 [整合測試] 對應 Scenario「登入成功導向帶代碼」「session 沒有 nonce」：
  - 有 nonce → `#code=`，不含 `token=`，該會員的 `tokens()->count()` 不變。
  - 沒有 nonce → `oauth_failed`；以 `Socialite::shouldReceive('driver')->never()` 斷言沒有呼叫 Socialite，`users`、`social_accounts` 筆數不變。
- [x] 3.8 [整合測試] 新增 `tests/Feature/GoogleTokenExchangeTest.php`，對應 Scenario「正確的代碼與 nonce」：
  - 由 callback 取得 code（從 Location 的 fragment 解析）。
  - exchange → 200，`data.token` 呼叫 `GET /api/member/profile` 得 200 且 id 正確，`tokens()->count()` 加 1。
- [x] 3.9 [整合測試] `GoogleTokenExchangeTest`，對應 Scenario「代碼只能使用一次」「nonce 不符（login CSRF）」「代碼過期」：
  - 第二次使用同一組 code 與 nonce → 401，message 為「登入代碼無效或已過期」。
  - 錯誤的 nonce → 401，之後即使改用正確的 nonce 也是 401（代碼已失效，design D5）。
  - `$this->travel(61)->seconds()` 後 → 401。
  - 以上各情況都斷言沒有新增 token。
- [x] 3.9a [整合測試] `GoogleTokenExchangeTest`，對應 Scenario「代碼對應的使用者已被刪除」「代碼對應的使用者角色已不是 member」：
  - 由 callback 取得有效的 code 與 nonce 後，分別刪除該使用者、把 role 改為 `provider`。
  - exchange → 401，message 為「登入代碼無效或已過期」，`personal_access_tokens` 筆數不變。
- [x] 3.10 [整合測試] `GoogleTokenExchangeTest`，對應 Scenario「缺少欄位」：缺 `code`、缺 `nonce` → 422，`status` 為 false，`errors` 含對應欄位
- [x] 3.11 [整合測試] `GoogleTokenExchangeTest`，對應 Scenario「各角色呼叫 exchange 的結果只取決於代碼」：
  - 未登入、member、provider、admin 的 token 帶無效代碼 → 都是 401。
  - provider token 帶有效代碼與 nonce → 200，發出的 token 屬於代碼對應的會員（`PersonalAccessToken::findToken` 的 `tokenable_id`）。
- [x] 3.12 [整合測試] `GoogleTokenExchangeTest`，對應 Scenario「超過頻率上限」：同一來源連續 11 次 → 第 11 次 429。另測同一 IP 先對 `/api/member/login` 送 10 次後，exchange 仍回 401 而不是 429（確認頻率桶獨立，design D7）

## 4. 不保存 Google token（S10）

- [x] 4.1 [後端] `redirectToGoogle()` 的 `with()` 只保留 `state`，移除 `access_type`、`prompt`；`handleGoogleCallback()` 建立 `SocialAccount` 時不再傳 `access_token`、`refresh_token`、`expires_in`（design D8）
- [x] 4.2 [後端] `app/Models/SocialAccount.php`：`$fillable` 移除 `access_token`、`refresh_token`、`expires_in`（`$hidden` 保留現有的 `access_token`、`refresh_token`，欄位刪除前仍要避免序列化外洩）
- [x] 4.3 [後端] 新增 migration `database/migrations/<timestamp>_clear_google_tokens_from_social_accounts.php`：
  - 以 `DB::table('social_accounts')` 將三個欄位中任一非 null 的列，三欄都更新為 null。
  - `down()` 為空，並以註解說明原因。
  - 這個檔案只做這一件事（design D8）。
- [x] 4.4 [整合測試] 對應 Scenario「授權 URL 不申請離線權限」：合法 nonce 呼叫 redirect，斷言 Location 不含 `access_type=offline`、不含 `prompt=consent`
- [x] 4.5 [整合測試] 對應 Scenario「新建立的綁定不含 token」：fake Google user 帶 token 與 refreshToken，首次登入後新的 `social_accounts` 列三個欄位皆為 null
- [x] 4.6 [整合測試] 新增 `tests/Feature/ClearGoogleTokensMigrationTest.php`，對應 Scenario「清除既有 token 的 migration」：
  - 以 `DB::table` 插入一列三個欄位都有值的資料。
  - 以 `(require database_path('migrations/<檔名>'))->up()` 執行兩次，都不丟例外。
  - 三個欄位皆為 null，`user_id`、`provider`、`provider_id`、`provider_email` 不變。

## 5. Swagger

- [x] 5.1 [後端] `app/Docs/AuthSupplementDoc.php`：
  - `googleRedirect` 改為必填 query `nonce`、302 回應。
  - callback 改為 302，並列出成功的 `#code=` 與三種錯誤碼。
  - 新增 `POST /auth/google/exchange`（request `code`、`nonce`；200／401／422／429；不標 bearerAuth）。
- [x] 5.2 [整合測試] 對應 swagger-auth-supplement Scenario「Google OAuth 端點文件化」：`php artisan l5-swagger:generate` 成功，產生的 `api-docs.json` 有 `/auth/google/exchange` 的 post，且 `/auth/google/redirect` 的 parameters 含 `nonce`。Scenario「change-password 端點文件化」未變更，以同一份 json 確認三個 change-password 路徑仍存在（迴歸）

## 6. 前端

前端沒有測試框架，第 6 組的行為由第 7 組的手動驗收（7.4–7.7）覆蓋。

- [x] 6.1 [前端] `frontend/src/views/LoginView.vue` 的 `loginWithGoogle()`：
  - 以 `crypto.getRandomValues(new Uint8Array(32))` 產生 hex nonce，存入 sessionStorage `oauth_nonce`，再導航到 `/api/auth/google/redirect?nonce=...`。
  - 錯誤訊息改為以 `route.query.error` 對照表顯示 `oauth_failed`、`oauth_email_exists`、`oauth_email_unverified` 三種，以 `{{ }}` 輸出，不用 `v-html`。
- [x] 6.2 [前端] `frontend/src/views/AuthCallbackView.vue`：
  - 從 hash 讀 `code`，從 sessionStorage 讀 nonce 並立即移除，再以 `history.replaceState` 清除 hash。
  - 缺任何一個就導向 `/login?error=oauth_failed`，不呼叫 API。
  - 否則 `POST /api/auth/google/exchange`：成功後沿用現有的 profile 取得與 `auth.setAuth()`；失敗時不存 token，導向 `oauth_failed`。
  - 移除讀取 `#token=` 的程式。
- [x] 6.2a [前端]（實作時追加）`frontend/src/api/axios.js` 的 `isAuthEndpoint` 加入 `/auth/google/exchange`：否則 exchange 回 401 會觸發 refresh 流程並導回沒有錯誤訊息的 `/login`，而不是 6.2 要求的 `oauth_failed`。
- [x] 6.3 [前端] `npm --prefix frontend run lint` 與 `npm --prefix frontend run build` 通過

## 7. 整體驗證與手動驗收

- [x] 7.1 [整合測試] 容器內執行完整 `php artisan test`，全部通過；對本次改動的 PHP 檔案逐檔執行 `./vendor/bin/pint --test`（格式化另開 `style:` commit）；`./vendor/bin/phpstan analyse --memory-limit=1G` 通過，且不新增 baseline 項目
- [x] 7.2 [整合測試] `bash docker/check-migrations.sh 1 --seed` 通過（data migration 在 MySQL 8 上執行成功）
- [x] 7.3 [整合測試] `openspec validate harden-oauth-account-linking --strict` 通過
- [x] 7.4 [整合測試] 手動驗收（本機或部署後），對應 member-portal-ui Scenario「Google OAuth 登入」「OAuth callback 成功取得 token」「URL 中不留存 token」：
  - 點「以 Google 登入」，網址帶 `nonce=`。
  - 完成授權後導到 `/courses`，網址列沒有 `code=`，sessionStorage 沒有 `oauth_nonce`，且有 `token`。
  - 在 callback 頁重新整理、兩個分頁同時發起 Google 登入：失敗的一方導到 `/login?error=oauth_failed`，重試可成功（design Risks）。
- [x] 7.5 [整合測試] 手動驗收，對應 Scenario「OAuth callback 缺少 token」「exchange 失敗」「URL 直接帶入 token 不會登入」：
  - 直接開以下網址，都導到 `/login?error=oauth_failed`，且 sessionStorage 沒有 `token`：
    - `/auth/callback`
    - `/auth/callback#code=abc`，sessionStorage 沒有 `oauth_nonce`（不應送出 exchange 請求，可在 Network 面板確認）
    - `/auth/callback#code=abc`，sessionStorage 有任意 `oauth_nonce`（exchange 回 401）
    - `/auth/callback#token=xyz`
- [x] 7.6 [整合測試] 手動驗收，對應 Scenario「Google 帳號的 email 已被註冊」「Google 帳號的 email 未驗證」：開 `/login?error=oauth_email_exists` 與 `/login?error=oauth_email_unverified`，顯示對應的提示文字
- [x] 7.7 [整合測試] 手動迴歸，對應 member-portal-ui Scenario「Email/Password 登入成功」「登入失敗」「超過登入頻率限制」：密碼登入成功後導到 `/courses`；錯誤密碼顯示錯誤訊息；1 分鐘內第 11 次請求觸發 429 時顯示錯誤訊息

## Workflow follow-up

- 本 change 會改認證流程且含破壞性 data migration：規劃獨立成一個 PR，先跑 `spec-reviewer`、再跑 `design-hardener`。
- 實作 PR merge 前：使用者在 VPS 執行 design.md「Migration Plan」的唯讀預檢 SQL 與 `mysqldump` 備份；PR 描述標明含破壞性 migration。
- 實作完成後依序執行 `hardener` → `strict-reviewer`。
- 歸檔時：在 `docs/analysis/2026-12-21-security-review.md` 勾選 S2、S9、S10。
- `member-portal-ui`「超過登入頻率限制」原寫 5 次／分，已在本 change 的 MODIFIED 區塊改為 10 次，與 `login-rate-limiting` 主規格及 `throttle:10,1` 一致。
- `member-portal-ui` 的 Scenario 名稱「OAuth callback 成功取得 token」「OAuth callback 缺少 token」沿用舊名：OpenSpec 的 MODIFIED 區塊必須保留既有 Scenario 名稱，內容已改為 code／nonce 流程。
