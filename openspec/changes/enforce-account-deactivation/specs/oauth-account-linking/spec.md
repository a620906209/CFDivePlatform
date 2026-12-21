## MODIFIED Requirements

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
