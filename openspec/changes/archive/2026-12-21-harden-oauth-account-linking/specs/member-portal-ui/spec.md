## MODIFIED Requirements

### Requirement: 登入頁
前端 SHALL 提供 `/login` 頁面，供會員以 email/password 登入，以及 Google OAuth 登入入口。

#### Scenario: Email/Password 登入成功
- **WHEN** 使用者填入正確的 email 與 password 並送出
- **THEN** 呼叫 `POST /api/member/login`，儲存回傳的 token 至 sessionStorage，導航至 `/courses`

#### Scenario: 登入失敗
- **WHEN** 使用者填入錯誤的 email 或 password
- **THEN** 頁面顯示錯誤訊息，不跳轉

#### Scenario: Google OAuth 登入
- **WHEN** 使用者點擊「以 Google 登入」按鈕
- **THEN** 前端以瀏覽器的密碼學亂數產生 32 bytes 的 nonce（64 個小寫十六進位字元），存入 sessionStorage，再將瀏覽器導航至後端 `GET /api/auth/google/redirect?nonce=<nonce>`，開始 OAuth 流程

#### Scenario: 超過登入頻率限制
- **WHEN** 同一 IP 在 1 分鐘內送出超過 10 次登入請求（與 `login-rate-limiting` 及實作 `throttle:10,1` 一致）
- **THEN** 前端顯示適當的錯誤訊息（對應後端回傳的 HTTP 429）

#### Scenario: Google 帳號的 email 已被註冊
- **WHEN** 瀏覽器被導向 `/login?error=oauth_email_exists`
- **THEN** 頁面顯示「此 Email 已註冊，請改用密碼登入」提示

#### Scenario: Google 帳號的 email 未驗證
- **WHEN** 瀏覽器被導向 `/login?error=oauth_email_unverified`
- **THEN** 頁面顯示「此 Google 帳號的 Email 尚未驗證，無法登入」提示

---

### Requirement: Google OAuth Callback 處理
前端 SHALL 在 `/auth/callback` 路由讀取 URL fragment（`#code=<value>`）中的一次性代碼，連同 sessionStorage 中發起登入時的 nonce 呼叫 `POST /api/auth/google/exchange` 換取 Sanctum token，將 token 存入 sessionStorage 並導航至 `/courses`。讀取後 SHALL 立即從 sessionStorage 移除 nonce，並清除網址上的 fragment。前端 SHALL NOT 再接受 URL 中直接帶入的 token。

#### Scenario: OAuth callback 成功取得 token
- **WHEN** 後端 OAuth callback redirect 到 `/auth/callback#code=<code>`，且 sessionStorage 有 nonce
- **THEN** 前端呼叫 exchange 端點取得 token，呼叫 `/api/member/profile` 取得使用者資料，呼叫 `auth.setAuth()` 儲存認證狀態，sessionStorage 中不再有 nonce，並導航至 `/courses`

#### Scenario: OAuth callback 缺少 token
- **WHEN** redirect 到 `/auth/callback`，但 hash 中沒有 `code` 參數，或 sessionStorage 中沒有 nonce
- **THEN** 前端不呼叫 exchange 端點，導航至 `/login?error=oauth_failed`，顯示錯誤訊息

#### Scenario: URL 中不留存 token
- **WHEN** callback 頁面讀取一次性代碼後（不論 exchange 成功或失敗）
- **THEN** 瀏覽器網址列不顯示代碼（使用 `history.replaceState` 清除 hash）

#### Scenario: exchange 失敗
- **WHEN** exchange 端點回應 401
- **THEN** 前端不儲存任何 token，導航至 `/login?error=oauth_failed`

#### Scenario: URL 直接帶入 token 不會登入
- **WHEN** 使用者開啟 `/auth/callback#token=<任意值>`
- **THEN** 前端不把該值存入 sessionStorage，導航至 `/login?error=oauth_failed`
