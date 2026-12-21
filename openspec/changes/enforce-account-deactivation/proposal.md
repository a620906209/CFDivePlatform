## Why

管理員停用帳號（`is_active=false`）後，系統只在三個密碼登入端點檢查 `is_active`（資安審查 S1，`docs/analysis/2026-12-21-security-review.md`）。被停用的人可以：

- 繼續用停用前的 token 存取所有已登入路由；
- 用 refresh 不斷換新 token；
- 會員可以改用 Google 登入；
- 被停用教練的課程仍公開，也仍可被預約。

停用是管理員處置濫用帳號唯一的手段，目前實際上沒有效果。`admin-user-management` 規格定義了停用，卻沒有寫出停用後的效果。

正式環境預檢（2026-12-21）：停用帳號 0 筆，停用且仍有 token 0 筆。這個變更上線時不會讓任何現有使用者被登出。

## What Changes

- **已登入路由檢查 `is_active`**
  - 新增 `active` middleware（`EnsureActiveUser`）。已登入但 `is_active=false` 的使用者，一律回應 HTTP 403 `{ status: false, message: "帳號已被停用" }`。
  - 套用範圍：所有掛 `auth:sanctum` 的路由，包括 member／provider／admin 群組（含各自的 refresh 與 logout）、通知、即時訊息、`/reviews/{id}/helpful`、通用 `/logout`、`/user`、`Broadcast::routes`。
- **停用時撤銷 token**
  - 管理員停用會員或教練時，同時刪除該使用者全部 Sanctum token。重新啟用不會發出 token。
  - 停用與啟用的邏輯抽成 `app/Services/AccountStatusService`，兩個 toggle-active 端點的回應格式不變。
- **Google 登入拒絕停用帳號**
  - callback：已綁定的會員被停用時，導向 `/login?error=account_disabled`，不產生登入代碼。
  - exchange：產生代碼後、換 token 前才被停用的會員，回應 401「登入代碼無效或已過期」。
  - 登入頁新增 `account_disabled` 的提示文字。
- **停用教練的課程不公開、不可預約**
  - 公開課程端點（列表、詳情、時段、評價）排除停用教練的課程。
  - `POST /api/member/bookings` 對這些課程回 422「此課程目前不開放預約」。
  - 停用或啟用教練時，在 commit 後清除 `diving_offers` 快取：清除成功且沒有舊請求於清除後寫回快取時，列表立即生效（清除前已開始查詢、清除後才寫回的請求會重新快取舊結果，之後的查詢最長 180 秒仍可能讀到，屬既有競態，另開 change 處理）；清除失敗（best-effort，回應仍為 200）且快取仍可讀寫時，列表最遲在快取 TTL（180 秒）後生效；快取服務整個不可用時列表端點本身無法讀取快取，不在此保證範圍內。詳情、時段、評價與預約不走快取，一律立即生效。
- **保證範圍**：停用效果適用於停用寫入之後才開始的請求。停用前已通過檢查、仍在執行中的請求（例如 refresh、建立預約）可能照常完成；它產生的 token 之後同樣會被擋下。
- **不在範圍內**
  - 停用教練的既有預約維持原狀（使用者決定，比照撤銷審核的既有規則）：pending 由排程自動失效，confirmed 照常自動完成。會員仍可在聊天室留言，但教練無法回覆。
  - 已建立的 Reverb WebSocket 連線不會被主動中斷。
  - 停用會員過去發表的評價照常顯示。

**API 與前端行為影響**
- 回應格式不變，但被停用者原本會成功的請求改回 HTTP 403。
- 公開課程列表的內容會改變（排除停用教練）。
- 前端只有登入頁新增一種錯誤提示。被停用者的 token 已被撤銷，前端會走既有的「401 → refresh 失敗 → 登出」流程，不需要另外處理 403。

## Capabilities

### New Capabilities
- `account-deactivation`：停用帳號的強制效果，包括已登入路由的 `is_active` 檢查（含 refresh、共用路由、廣播授權），以及停用時撤銷 token。

### Modified Capabilities
- `admin-user-management`：會員與教練的 toggle-active 補上停用效果——撤銷 token；教練另外清除課程快取。
- `provider-verification`：「不對公開端點曝光」與「不可建立新預約」的條件，加上教練帳號必須是啟用狀態。
- `oauth-account-linking`：「沿用既有 Google 綁定登入」加上停用會員導向 `account_disabled`。
- `oauth-token-exchange`：「以代碼換取 token」把「使用者已被停用」列入 401 的情況。
- `member-portal-ui`：登入頁新增 `account_disabled` 提示。
- `swagger-auth-supplement`：Google callback 的錯誤代碼列表加入 `account_disabled`。

## Impact

- **後端**
  - 新增 `app/Http/Middleware/EnsureActiveUser.php`、`app/Services/AccountStatusService.php`。
  - 修改 `bootstrap/app.php`（alias）、`routes/api.php`（middleware）、`AdminUserController`、`SocialAuthController`、`DivingOffer::scopeVisibleToPublic`、`MemberBookingController::store`。
- **前端**：`frontend/src/views/LoginView.vue`。
- **文件**：`app/Docs/AuthSupplementDoc.php`、`app/Docs/AdminApiDoc.php`（toggle-active 說明）。
- **測試**
  - 新增 `tests/Feature/AccountDeactivationTest.php`。
  - 擴充 OAuth、可見性、預約、admin 相關測試。
- **部署**：無 migration、無新套件、無設定變更。這個變更改了授權模型，依 CLAUDE.md，規劃獨立成一個 PR，並經過 `design-hardener`。
