# Proposal

## Why

安全審查（`docs/analysis/2026-12-21-security-review.md`）發現 Google OAuth 登入有三個問題，都集中在 `SocialAuthController` 與前端 `AuthCallbackView.vue`：

- **S2（高）**：Google 登入遇到相同 email、尚未綁定的既有帳號時會自動綁定，而且不檢查 Google 的 `email_verified`。註冊不需驗證 email，所以攻擊者可以先用受害者的 email 註冊，等受害者用 Google 登入後，再用自己設定的密碼接管帳號（pre-account takeover）。2026-12-21 已決定採用方案 A：不自動綁定。
- **S9（低）**：前端 callback 直接接受 URL fragment 中的任意 `#token=`，攻擊者可以誘導受害者登入攻擊者的帳號（login CSRF）。
- **S10（低）**：後端申請了用不到的 `offline` 權限，並以明文保存 Google access／refresh token。

## What Changes

- **BREAKING（行為）**：Google callback 遇到「同 email 的既有帳號、但沒有對應的 social account」時，不再自動綁定，改為導向 `/login?error=oauth_email_exists`，不建立 social account，也不發 token。不論既有帳號是哪個角色都一樣處理（原本 provider／admin 會收到 JSON 403）。
- Google 回傳的 `email_verified` 不是 `true` 時，拒絕登入，導向 `/login?error=oauth_email_unverified`，不建立任何資料。
- 比對與建立帳號前，先將 Google email 正規化（trim + 小寫）。
- 新使用者的 `users`、`member_profiles`、`social_accounts` 三筆寫入改成在同一個 transaction 內完成。原本 `MemberProfile` 建立失敗時會吞掉例外，留下沒有 profile 的會員，這個行為一併移除。
- **BREAKING（API／前端契約）**：callback 不再把 Sanctum token 放進 URL，改為導向 `/auth/callback#code=<一次性代碼>`。前端以新端點 `POST /api/auth/google/exchange`（`code` + `nonce`）換取 token：
  - 代碼 60 秒內有效，只能使用一次。
  - 代碼與發起登入時前端產生的 `nonce` 綁定，用來防 login CSRF。
  - `GET /api/auth/google/redirect` 新增必填的 `nonce` query 參數；缺少或格式不符時導向 `/login?error=oauth_failed`。
- 移除 `access_type=offline` 與 `prompt=consent`；不再保存 Google 的 `access_token`、`refresh_token`、`expires_in`。另以 data migration 將既有資料清為 `NULL`（**會更新既有資料，視為破壞性 migration**）。
- 前端：
  - `LoginView.vue`：產生 nonce 後才導向後端，並新增兩個錯誤碼的提示訊息。
  - `AuthCallbackView.vue`：改為讀取 `code`、呼叫 exchange 端點。
- Swagger（`app/Docs/AuthSupplementDoc.php`）：同步 redirect、callback 的實際行為，並新增 exchange 端點。

**不在本次範圍**：
- 已登入狀態下主動綁定 Google 帳號的端點（方案 A 的後續，另開 change）。
- email 驗證流程（`MustVerifyEmail`）。
- 停用帳號（`is_active=false`）的 OAuth 登入限制（屬於 S1 `enforce-account-deactivation`）。
- 已綁定 social account、但角色不是 member 時回 JSON 403 的既有行為維持不變。

## Capabilities

### New Capabilities
- `oauth-account-linking`：Google 登入時，Google 身分如何對應到本地帳號（既有綁定、同 email 帳號、新帳號），包含 `email_verified` 檢查、email 正規化、建立新帳號的交易邊界，以及不保存 Google token 的規則。
- `oauth-token-exchange`：OAuth 完成後，如何把登入結果安全交給前端，包含 nonce 綁定、一次性代碼與 exchange 端點。

### Modified Capabilities
- `auth-test-coverage`：「State 正確時完成 OAuth 登入」的預期結果，從 `#token=` 改為 `#code=`。
- `member-portal-ui`：「Google OAuth 登入」改為先產生 nonce；「Google OAuth Callback 處理」改為以 code 換 token。登入頁新增兩個錯誤碼的提示。另外，這兩條 requirement 原本都寫 token 存入 localStorage，與實作（sessionStorage）不一致，這次一併更正。
- `swagger-auth-supplement`：Google OAuth 端點文件改為反映實際的 redirect 行為，並新增 exchange 端點。

`oauth-state-validation` 的 state 規則不變，不修改。

## Impact

- **後端**：
  - `app/Http/Controllers/API/SocialAuthController.php`
  - `app/Models/SocialAccount.php`（`$fillable` 移除三個 token 欄位）
  - `routes/api.php`（新增 exchange 路由，掛 throttle）
  - `app/Docs/AuthSupplementDoc.php`
- **前端**：`frontend/src/views/LoginView.vue`、`frontend/src/views/AuthCallbackView.vue`。
- **資料庫**：新增一個 data migration，把 `social_accounts` 的 `access_token`、`refresh_token`、`expires_in` 清為 `NULL`。不改 schema，欄位保留，之後再評估是否刪除。
- **Cache**：一次性代碼存在 cache（正式環境為 Redis），key 前綴 `oauth_code:`，TTL 60 秒。
- **API 回應格式**：
  - 新端點沿用 `{ status, message?, data }` 格式。
  - callback 的 redirect URL 從 `#token=` 改為 `#code=`，前後端必須一起部署。
  - 部署當下正在進行 OAuth 流程的使用者會失敗一次，重新登入即可。
- **測試**：擴充 `tests/Feature/AuthOAuthTest.php`；新增 exchange 端點與 data migration 的測試。
- **PR 切分**：這次會改認證流程，也包含 migration，所以依 CLAUDE.md 規劃獨立成一個 PR，並需經過 `design-hardener`。
