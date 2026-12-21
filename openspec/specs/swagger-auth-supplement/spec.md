# swagger-auth-supplement Specification

## Purpose

定義補全 Auth 相關端點的 Swagger 文件涵蓋範圍，包含 Google OAuth 與三角色的密碼變更端點。

## Requirements

### Requirement: Auth 補全端點 Swagger 文件

產生的 Swagger 文件 SHALL 包含下列 Auth 相關端點（Google OAuth、change-password）。註解放在 `app/Docs/` 下哪個檔案不屬於需求：目前 Google OAuth 位於 `AuthSupplementDoc.php`，三個 change-password 位於 `AuthApiDoc.php`。

#### Scenario: Google OAuth 端點文件化

- **WHEN** 開啟 Swagger UI
- **THEN** 以下端點均有文件：
  - `GET /auth/google/redirect`（query: 必填 `nonce`，64 個小寫十六進位字元；response: 302 導向 Google，nonce 缺少或格式不符時 302 導向前端 `/login?error=oauth_failed`；說明此端點由瀏覽器直接導航，不是 XHR）
  - `GET /auth/google/callback`（response: 302；成功時導向前端 `/auth/callback#code=<一次性代碼>`，失敗時導向 `/login?error=<oauth_failed | oauth_email_exists | oauth_email_unverified | account_disabled>`；說明此為 OAuth callback，通常由瀏覽器自動呼叫）
  - `POST /auth/google/exchange`（request: `code`、`nonce`；response: 200 `{ status, data: { token } }`、401 `{ status, message }`（message 為「登入代碼無效或已過期」，說明列出包含使用者已停用在內的失敗原因）、422 `{ status, message, errors }`、429 超過頻率限制；不需 bearerAuth）

#### Scenario: change-password 端點文件化（三個 role）

- **WHEN** 開啟 Swagger UI
- **THEN** 以下端點均有文件，各自標示對應 role 的 `security: bearerAuth`：
  - `PUT /member/change-password`（request: current_password、password、password_confirmation）
  - `PUT /provider/change-password`（同上）
  - `PUT /admin/change-password`（同上）
  - 422 驗證失敗 response 亦有定義
