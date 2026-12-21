# oauth-account-linking Specification

## Purpose
定義 Google 登入時，Google 身分如何對應到本地帳號：沿用既有綁定、拒絕自動綁定同 email 的既有帳號、建立新會員，以及不保存 Google token 的規則，用來防止預先佔用帳號後接管（pre-account takeover）。

## Requirements

### Requirement: Google email 必須已驗證
OAuth callback 在 state 驗證通過、取得 Google 使用者資料後，SHALL 先檢查 Google 回傳的 `email_verified`。值不是布林 `true`（包含 `false`、字串、缺少欄位）時，SHALL 導向 `{frontend_url}/login?error=oauth_email_unverified`，不建立或修改任何 `users`、`member_profiles`、`social_accounts` 資料，也不產生登入代碼。此檢查 SHALL 在查詢既有綁定之前執行。`email_verified` 為 `true` 但 email 為 null 或空字串時，SHALL 導向 `{frontend_url}/login?error=oauth_failed`，同樣不寫入任何資料，且不回應 HTTP 500。

#### Scenario: email_verified 為 false
- **WHEN** state 正確，Google 回傳 `email_verified: false`、email 為 `new@example.com`
- **THEN** 回應為 302，導向包含 `error=oauth_email_unverified` 的 URL；`users` 沒有 `new@example.com`，`social_accounts` 沒有新增，URL 不含 `#code=`

#### Scenario: 缺少 email_verified 欄位
- **WHEN** state 正確，Google 回傳的使用者資料沒有 `email_verified` 欄位
- **THEN** 回應為 302，導向包含 `error=oauth_email_unverified` 的 URL，不建立任何資料

#### Scenario: 已綁定的帳號但 email 未驗證
- **WHEN** `social_accounts` 已有 `provider=google`、`provider_id=g-1` 的綁定，Google 回傳同一 id 且 `email_verified: false`
- **THEN** 回應導向包含 `error=oauth_email_unverified` 的 URL，URL 不含 `#code=`

#### Scenario: Google 沒有回傳 email
- **WHEN** state 正確，Google 回傳 `email_verified: true`，但 email 為 null
- **THEN** 回應為 302，導向包含 `error=oauth_failed` 的 URL；`users`、`social_accounts` 筆數不變

### Requirement: 沿用既有 Google 綁定登入
Google id 已有對應的 `social_accounts`（`provider=google`）且使用者角色為 `member` 時，系統 SHALL 以該使用者完成登入，導向 `{frontend_url}/auth/callback#code=<一次性代碼>`，不新增 `users` 或 `social_accounts`。比對 SHALL 只依 Google id，不依 email。角色不是 `member` 時，維持既有行為：回應 HTTP 403 JSON `{ status: false, message: "只有會員可以使用 Google 登入" }`。角色為 `member` 但帳號已停用（`is_active = false`）時，SHALL 導向 `{frontend_url}/login?error=account_disabled`，不產生登入代碼、不建立 token；此檢查在角色檢查之後執行。「不產生登入代碼」指不寫入任何 `oauth_code:` 開頭的快取項目（不只是不放進導向網址）。

#### Scenario: 已綁定的會員再次登入
- **WHEN** 會員 A 已綁定 Google id `g-1`，callback 收到 id `g-1`、`email_verified: true`
- **THEN** 導向 URL 包含 `/auth/callback#code=`；`users`、`social_accounts` 筆數不變

#### Scenario: Google email 已變更但 id 相同
- **WHEN** 會員 A 綁定 Google id `g-1`（綁定時 email 為 `old@example.com`），callback 收到 id `g-1`、email `changed@example.com`、`email_verified: true`
- **THEN** 以會員 A 登入，導向 URL 包含 `#code=`，不建立新使用者

#### Scenario: 已綁定的使用者不是會員
- **WHEN** Google id `g-2` 綁定在角色為 `provider` 的使用者上，callback 收到 id `g-2`、`email_verified: true`
- **THEN** 回應 HTTP 403，JSON `status` 為 `false`，不產生登入代碼（沒有寫入 `oauth_code:` 快取）

#### Scenario: 已綁定的會員帳號已停用
- **WHEN** 會員 A 已綁定 Google id `g-1` 且 `is_active = false`，callback 收到 id `g-1`、`email_verified: true`
- **THEN** 回應 302，導向包含 `/login?error=account_disabled` 的 URL，不含 `#code=`；沒有寫入任何 `oauth_code:` 開頭的快取項目；會員 A 的 Sanctum token 數量不變，`users`、`social_accounts` 筆數不變

### Requirement: 不自動綁定同 email 的既有帳號
Google id 沒有對應的 `social_accounts`，但正規化後的 Google email 已存在於 `users` 時，系統 SHALL NOT 建立綁定，SHALL 導向 `{frontend_url}/login?error=oauth_email_exists`，不產生登入代碼。不論既有帳號的角色為何（member／provider／admin）都 SHALL 以相同方式處理。

#### Scenario: 同 email 的密碼會員帳號
- **WHEN** `users` 已有 member `victim@example.com`（沒有任何 social account），callback 收到新的 Google id `g-3`、email `victim@example.com`、`email_verified: true`
- **THEN** 回應 302，導向包含 `error=oauth_email_exists` 的 URL；`social_accounts` 筆數不變；該使用者的 Sanctum token 數量不變；URL 不含 `#code=`

#### Scenario: 同 email 的 provider 帳號
- **WHEN** `users` 已有 provider `coach@example.com`，callback 收到未綁定的 Google id、email `coach@example.com`、`email_verified: true`
- **THEN** 導向包含 `error=oauth_email_exists` 的 URL，`social_accounts` 筆數不變

#### Scenario: 同 email 的 admin 帳號
- **WHEN** `users` 已有 admin `admin@example.com`，callback 收到未綁定的 Google id、email `admin@example.com`、`email_verified: true`
- **THEN** 導向包含 `error=oauth_email_exists` 的 URL，`social_accounts` 筆數不變

#### Scenario: 大小寫與空白不同的 email 視為相同
- **WHEN** `users` 已有 member `victim@example.com`，callback 收到未綁定的 Google id、email ` Victim@Example.COM `、`email_verified: true`
- **THEN** 導向包含 `error=oauth_email_exists` 的 URL，不建立新使用者

### Requirement: 以 Google 身分建立新會員
Google id 沒有綁定、且正規化後的 email 不存在於 `users` 時，系統 SHALL 建立角色為 `member`、`is_active=true` 的使用者（email 以正規化後的值儲存，密碼為隨機值），以及對應的 `member_profiles` 與 `social_accounts`，再導向 `{frontend_url}/auth/callback#code=<一次性代碼>`。三筆資料 SHALL 全部成功或全部不寫入；任一筆失敗時 SHALL 導向 `{frontend_url}/login?error=oauth_failed`。

#### Scenario: 首次以 Google 登入
- **WHEN** callback 收到未綁定的 Google id `g-4`、email ` New@Example.com `、`email_verified: true`，`users` 中沒有此 email
- **THEN** `users` 新增一筆 email 為 `new@example.com`、role 為 `member`、`is_active` 為 true 的資料；`member_profiles` 與 `social_accounts`（`provider_id=g-4`）各新增一筆並指向該使用者；導向 URL 包含 `/auth/callback#code=`

#### Scenario: 建立會員資料失敗時整筆回滾
- **WHEN** 首次以 Google 登入，且寫入 `member_profiles` 時發生例外
- **THEN** 導向包含 `error=oauth_failed` 的 URL；`users` 與 `social_accounts` 都沒有留下這次的資料

### Requirement: 不保存 Google token
Google 授權請求 SHALL 只申請 `openid`、`profile`、`email` scope，且 SHALL NOT 帶 `access_type=offline` 或 `prompt=consent`。建立 `social_accounts` 時，`access_token`、`refresh_token`、`expires_in` SHALL 為 `NULL`。既有資料中這三個欄位 SHALL 由 data migration 清為 `NULL`；該 migration 重複執行 SHALL 不出錯，且不影響其他欄位。

#### Scenario: 授權 URL 不申請離線權限
- **WHEN** 前端以合法 nonce 呼叫 `GET /api/auth/google/redirect`
- **THEN** 回應 302 導向 Google，URL 不含 `access_type=offline`，也不含 `prompt=consent`

#### Scenario: 新建立的綁定不含 token
- **WHEN** 首次以 Google 登入成功，Google 回傳 access token 與 refresh token
- **THEN** 新的 `social_accounts` 列，`access_token`、`refresh_token`、`expires_in` 皆為 `NULL`

#### Scenario: 清除既有 token 的 migration
- **WHEN** `social_accounts` 有一列 `access_token`、`refresh_token`、`expires_in` 皆有值，執行該 data migration 兩次
- **THEN** 兩次都成功；該列三個欄位皆為 `NULL`，`user_id`、`provider`、`provider_id`、`provider_email` 不變
