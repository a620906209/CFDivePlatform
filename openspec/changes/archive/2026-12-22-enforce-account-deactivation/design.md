# Design

## Context

動機見 proposal.md 的 Why，需求見 `specs/`。影響設計的現況：

- `is_active` 只在 `AuthController` 的三個密碼登入方法檢查。Sanctum 的 `auth:sanctum` 不看 `is_active`。
- 角色 middleware（`EnsureAdmin`／`EnsureMember`／`EnsureProvider`）註冊在 `bootstrap/app.php` 的 alias，失敗時回 403 `{ status: false, message: "無權限存取" }`。
- 需要登入、但沒有角色 middleware 的路由（`routes/api.php`）：
  - `/reviews/{id}/helpful`（第 70 行）
  - 通知群組（第 161 行）
  - 即時訊息群組（第 170 行）
  - `/logout`、`/user`（第 179 行）
  - `Broadcast::routes(['middleware' => ['auth:sanctum']])`（第 25 行）
- 三個 refresh 端點都是：先刪除目前的 token，再建立新的 token。
- `User` 沒有把 `is_active` cast 成 boolean，所以從資料庫讀出來是 `0`／`1`。既有程式碼一律用 `! $user->is_active` 判斷。
- `AdminUserController` 的 `toggleMemberActive`／`toggleProviderActive` 直接寫 `is_active = ! is_active` 再 `save()`，沒有 transaction，也沒有其他副作用。
- 公開課程的可見性集中在 `DivingOffer::scopeVisibleToPublic`，列表、詳情、時段、評價四個端點都用它。
  - 列表結果放在 `Cache::tags(['diving_offers'])`，TTL 180 秒。
  - 審核狀態變更時，`AdminVerificationController` 已經會 `flush` 這個 tag。
- `MemberBookingController::store` 的 Layer 1 在 transaction 外檢查 `providerProfile?->is_verified`，並已 eager load `divingOffer.provider.providerProfile`。

## Goals / Non-Goals

**Goals：**
- 停用寫入資料庫之後才開始的請求，不論使用哪個 token，都不能完成需要登入的操作，包括 refresh、廣播頻道授權與 Google 登入。停用前已通過檢查的在途請求可能照常完成（見 Risks 的 refresh 與預約競態），但它產生的 token 之後同樣會被擋下；spec 的「保證範圍」與對應 scenario 以此為準。
- 以 middleware 作為單一判斷點，新路由只要照慣例掛上 middleware 就自動受保護。

**Non-Goals：**
- 不主動中斷已建立的 Reverb WebSocket 連線。這需要 Reverb server 端的連線管理，不在這次範圍。
- 不在 `User` 加上 `is_active` 的 boolean cast。加上之後，所有回傳 `User` 的 API 中 `is_active` 會從 `1` 變成 `true`，屬於回應格式變更，另案處理。
- 不處理 `provider_profiles.is_active` 這個舊欄位。這次一律只看 `users.is_active`。
- 不提供管理員停用其他管理員的功能。toggle 端點以 `findUser($id, role)` 限定只處理 member／provider，維持原狀。

## Decisions

### D1：新增 `active` middleware，排在 `auth:sanctum` 之後、角色 middleware 之前

`App\Http\Middleware\EnsureActiveUser`：

- 使用者存在且 `! $user->is_active` 時，回 403 `{ status: false, message: "帳號已被停用" }`。
- 沒有使用者時直接放行。理論上 `auth:sanctum` 已經先回 401，這裡不重複處理。

在 `bootstrap/app.php` 註冊 alias `active`。各路由的 middleware 改為：

| 路由 | middleware |
|---|---|
| member／provider／admin 群組 | `['auth:sanctum', 'active', '<role>']` |
| `/reviews/{id}/helpful`、通知、即時訊息、`/logout`、`/user` | `['auth:sanctum', 'active']` |
| `Broadcast::routes` | `['middleware' => ['auth:sanctum', 'active']]` |

- 排在角色 middleware 之前：被停用的人一律得到「帳號已被停用」，不會因為打錯角色的路由而看到「無權限存取」，訊息比較一致。spec 有對應的 scenario。
- **替代方案 A**：在角色 middleware 裡一併檢查 `is_active`。不採用：共用路由與廣播沒有角色 middleware，還是需要另一個檢查點。
- **替代方案 B**：用 Sanctum 的 `Sanctum::authenticateAccessTokensUsing` 讓停用帳號的 token 直接驗證失敗（401）。不採用：
  - 401 會觸發前端 refresh；
  - 而且無法回傳「帳號已被停用」的訊息，管理員與使用者都難以分辨原因。
- logout 也套用 `active`。被停用的人登出會得到 403。因為停用時 token 已經全部刪除，實際上只有「middleware 通過後才被停用」的極短競態才會碰到。前端既有的「token 失效 → 清除本機狀態」流程照常運作。

### D2：停用／啟用的邏輯抽成 `AccountStatusService::toggleActive(User $user): bool`

回傳切換後的 `is_active`，流程：

1. `DB::transaction` 內以 `lockForUpdate` 重新讀取該使用者，翻轉 `is_active` 並 `save()`。
2. 切換結果為停用時，在同一個 transaction 內呼叫 protected 方法 `revokeTokens($user)`（內容為 `$user->tokens()->delete()`）。獨立成方法，是為了讓測試能以 partial mock 模擬刪除失敗。
3. transaction commit 之後，若使用者是 provider，呼叫 protected 方法 `flushOfferCache()`（內容為 `Cache::tags(['diving_offers'])->flush()`；啟用、停用都清）。獨立成方法，是為了讓測試以 partial mock 模擬清除失敗，並在清除發生當下檢查 transaction 已 commit（`DB::transactionLevel()` 回到請求前的層數、資料庫中的 `is_active` 已是新值）。

設計理由：

- **token 刪除放在 transaction 內**：刪除失敗時整筆 rollback，`is_active` 不變。這樣就不會出現「顯示已停用、token 卻還在」的狀態。spec 的「token 刪除失敗」scenario 驗證這點。
- **加 `lockForUpdate`**：toggle 不是冪等操作。兩個並發請求若讀到同一個值，會寫入同一個結果，等於少翻一次，兩邊的回應卻各自宣稱成功。鎖住該使用者這一列就足以把兩次翻轉序列化。
- **快取清除是 best-effort**，以 `try/catch (Throwable)` 包住並 `report($e)`，不讓請求失敗。理由：
  - 這時狀態已經 commit。若回 500，管理員很可能再按一次，反而把帳號切回去。
  - 清除失敗、但快取仍可讀寫時（例如只有 flush 失敗），已快取的列表最多 180 秒（TTL）後就會更新。若快取服務整個不可用，列表端點本身的讀取就會失敗，屬於既有行為，不在本次保證範圍內。
  - 詳情、時段、評價、預約端點本來就不走這個快取，會立即生效。
  - spec 以兩個 scenario 分別定義：清除成功時列表立即反映；清除失敗（快取仍可讀寫）時回應仍為 200，列表最遲在快取 TTL（180 秒）後反映，其他公開端點仍立即生效。兩者都以測試驗證（tasks 2.2，以 `travel()` 推進時間驗證 180 秒上限）。
- **Controller 的改動**：只把原本的翻轉與 `save()` 換成呼叫 service。`checkAdmin()`、`findUser()`、404 訊息與回應格式都不變。
- **替代方案**：用 `User` model 的 `updated` 事件撤銷 token。不採用，原因有兩個：
  - 任何路徑改到 `is_active` 都會隱式觸發，行為不容易追蹤；
  - 也無法把快取清除放在 commit 之後。

### D3：Google 登入

- **callback**：在既有的「`role !== 'member'` → 403 JSON」之後，加上 `! $user->is_active` → `redirectToLoginWithError('account_disabled')`。
  - 只在「已綁定」分支需要這個檢查。新建立的會員一定是 `is_active=true`；同 email 的既有帳號在前一步就已經導向 `oauth_email_exists`。
- **exchange**：把既有條件 `$user === null || $user->role !== 'member'` 擴充為 `|| ! $user->is_active`，回傳同一個 `invalidLoginCodeResponse()`，與其他失敗情況不可區分。
- **前端**：在 `LoginView.vue` 的 `OAUTH_ERROR_MESSAGES` 加入 `account_disabled: '此帳號已被停用'`。沿用既有的 `{{ }}` 文字插值，不使用 `v-html`。

### D4：課程可見性與預約

`scopeVisibleToPublic` 的第二個條件改為：教練存在、`is_active = true`，且 profile 為 approved。寫法是在 `orWhereHas('provider', ...)` 內同時加上 `where('is_active', true)` 與巢狀的 `whereHas('providerProfile', ...)`。四個公開端點都透過這個 scope，所以會一起生效。

`MemberBookingController::store` 的 Layer 1 條件改為：

```php
$offer->provider_id !== null
    && ! ($offer->provider?->is_active && $offer->provider?->providerProfile?->is_verified)
```

- 回應的訊息與狀態碼不變。
- `provider` 已經 eager load，不會產生新的查詢。

### D5：Swagger 文件

- 不為每個端點逐一加上 403「帳號已被停用」。這類共通的錯誤回應，專案過去沒有逐端點標註（例如 401），逐一加上只會讓文件難以維護。
- 只更新兩處：
  - `AuthSupplementDoc` 的 callback 錯誤代碼列表；
  - `AdminApiDoc` 兩個 toggle-active 端點的說明，寫明停用會撤銷全部 token，教練另外會清除課程快取。

### 測試例外

- **適用**：`member-portal-ui`「登入頁」requirement 的全部 7 個 Scenario（Email/Password 登入成功、登入失敗、Google OAuth 登入、超過登入頻率限制、email 已被註冊、email 未驗證、帳號已停用）。本次只新增「帳號已停用」，其餘 6 個是 MODIFIED delta 必須完整複製的既有 Scenario，行為沒有改動，但同樣沒有自動化測試，一併列入例外並以人工步驟回歸檢查。
- **理由**：`frontend/` 沒有任何元件或 E2E 測試框架（沒有 vitest／jest／playwright／cypress）。只為了一行靜態字串對照表引入測試框架，不符合最小變更。既有的 `oauth_email_exists`、`oauth_email_unverified` 提示也是同樣的狀況。
- **替代驗證**（可重現、可否證）：tasks 6.5 逐一列出 7 個 Scenario 的操作與判定條件（例如開啟 `/login?error=account_disabled` 畫面必須出現「此帳號已被停用」；開啟未知代碼時不得出現任何提示；Google 登入時 sessionStorage 的 `oauth_nonce` 必須與導向網址的 `nonce` 相同）。另外 lint 與 build 必須通過。
- **nonce 亂數來源**：只看瀏覽器端的值無法區分密碼學亂數與一般亂數，原始碼字串檢查也可能因註解或未使用的程式碼而假通過。所以 6.5 以執行期探針驗證：在 Console 包裝 `crypto.getRandomValues` 記錄每次輸出，點擊 Google 登入後，導向網址的 `nonce` 必須等於這次 32 bytes `Uint8Array` 輸出的十六進位值。本次不改動這段程式碼，此檢查是回歸保護。
- Swagger 的 Scenario 不適用例外，以 Feature 測試在記憶體中產生 OpenAPI 文件並斷言內容（tasks 3.5）。requirement 原本把文件限定在 `AuthSupplementDoc.php`，但 change-password 的註解實際在 `AuthApiDoc.php`（既有主規格就不一致）；本次把需求改為「產生的文件包含這些端點」，歸檔時同步到主規格。

### 安全確認

- **輸入驗證**：沒有新增輸入參數。toggle 端點的路由參數 `$id` 沿用既有的 `findUser`，exchange 沿用 `GoogleTokenExchangeRequest`。沒有拼接 SQL。
- **資料庫**：全程使用 Eloquent。
  - toggle 會同時寫入 `users` 與 `personal_access_tokens` 兩張表，所以放在 `DB::transaction` 內，並以 `lockForUpdate` 鎖住該使用者。
  - 可見性 scope 是 `whereHas` 子查詢，不會產生 N+1。
  - 預約端點的 relation 已經 eager load。
- **權限**：
  - toggle 端點維持 `admin` middleware 加上 `checkAdmin()`。
  - 新的 `active` middleware 只會額外擋下請求，不會開放任何原本被擋的存取。
  - 跨角色測試：既有的 `AdminEndpointAuthTest` 只涵蓋 admin 的 GET 端點，`AdminUserManagementTest::test_non_admin_is_forbidden` 也只測 member 打 GET，兩者都沒有涵蓋 toggle-active。因此 tasks 2.2 新增兩個 `PUT .../toggle-active` 端點的 admin（200）／member（403）／provider（403）／未登入（401）測試，並斷言被拒絕時目標帳號的 `is_active` 與 token 數量不變。`account-deactivation` spec 涵蓋三個角色的停用者，以及未登入的情況。
- **前端**：只新增一個靜態的訊息字串，`route.query.error` 只用來當作查表的 key，不會被渲染進 DOM。
- **輸出與日誌**：
  - 403 的訊息不含任何帳號資訊。
  - 快取清除失敗時只 `report($e)`，不記錄使用者資料。
  - 不記錄 token。

## Risks / Trade-offs

- **[refresh 競態]** 請求先通過 `active` middleware，接著管理員停用帳號並刪除全部 token，然後 refresh handler 才建立新 token。這時被停用的人會拿到一個新 token。
  - → middleware 才是真正的保證：這個新 token 的下一個請求就會被 `active` 擋下。撤銷 token 只是清理，不是唯一的防線。
  - → 被遺留的 token 會在 Sanctum 的到期時間後由 `sanctum:prune-expired` 清除。
- **[預約競態]** Layer 1 的教練狀態檢查在 transaction 與鎖之外。檢查通過之後、寫入之前，教練如果剛好被停用，仍可能建立一筆預約。
  - → 與既有的審核狀態檢查是同一個時間窗口，結果等同「停用前已存在的預約」，依決定維持原狀。不在鎖內重查教練狀態。
- **[404 先於 403]** `SubstituteBindings` 可能比 `active` 更早執行。被停用的人請求一個不存在的 `{booking}`，會先得到 404 而不是 403。
  - → 這只會洩漏「該 id 不存在」，而原本的端點對有權限的使用者也會回同樣的資訊，不構成新的洩漏。測試一律使用存在的資源。
- **[既有 WebSocket 連線]** 已經訂閱成功的 Reverb 連線，在停用後仍可持續收到廣播，直到斷線為止。
  - → 重新連線時會重新做頻道授權，屆時被 `active` 擋下。接受為已知限制，proposal 已列為不在範圍內。
- **[停用教練的既有預約]** pending 與 confirmed 的預約維持原狀。會員可以留言，但教練無法回覆。
  - → 使用者已決定維持原狀；pending 由既有排程自動失效。
- **[`is_active` 在 `$fillable` 內]** `User::$fillable` 包含 `is_active`。目前沒有端點把使用者輸入整包寫進 `User`，所以不構成這次的風險。
  - → 不在本次範圍修改，記錄起來供後續審查。
- **[列表生成與清除的競態]** 公開列表在 cache miss 時先查資料庫、再寫入快取。若某個列表請求在停用 commit 之前查到舊狀態，卻在清除快取之後才寫回，舊列表會被重新快取，最長 180 秒。Laravel 的 Redis tagged cache 以 tag 名稱決定命名空間，清除後的寫回仍然有效。
  - → 同樣的競態已存在於審核通過／退回與課程新增／修改／刪除共 5 處清除點，不是本次引入。由於舊請求的寫回會影響清除後才開始的查詢，本次 spec（admin-user-management 與 provider-verification）只在「沒有舊請求於清除後寫回快取」的情況下保證列表反映新狀態；6 處清除點改用版本號 key 的修正另開 change 統一處理。
- **[SQLite 測試限制]** `lockForUpdate` 在 SQLite 上沒有實際效果，並發 toggle 的序列化無法用自動化測試驗證；`Cache::tags` 在測試中使用的是 array driver。
  - → PR 中註明「並發行為未在 MySQL 驗證」。快取清除的效果以「先快取、toggle 後再查詢」的 Feature 測試驗證。

## Migration Plan

- 沒有 migration、沒有新套件、沒有設定變更。
- 部署時，新程式碼在 `docker compose up -d` 之後立即生效。正式環境預檢顯示停用帳號為 0 筆，上線時不會有人被登出。
- **rollback**：revert 這個 PR 並重新部署即可。已撤銷的 token 無法還原，但預檢顯示沒有受影響的帳號。
- 部署後的人工驗證列在 tasks.md 最後一組。
