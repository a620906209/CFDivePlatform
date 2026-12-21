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

#### Scenario: 帳號已停用
- **WHEN** 瀏覽器被導向 `/login?error=account_disabled`
- **THEN** 頁面顯示「此帳號已被停用」提示
