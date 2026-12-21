# Tasks

測試一律以 CLAUDE.md 的容器指令執行（`cfdive-test-gd` image），可加 `--filter=<TestName>`。每個測試任務先在修正前執行一次，確認會失敗（紅燈），再實作讓它通過；無法先紅燈的測試要在回報中說明原因。

## Scenario 對應表

每個 delta Scenario 都對應到下列其中一種驗證。「既有」表示該測試已存在、本次不修改，但必須在 5.1 的完整測試中通過；實作時若發現方法名稱不同，以實際名稱更新此表。

| Spec | Scenario | 驗證 |
|---|---|---|
| account-deactivation | 停用的 member／provider／admin 以舊 token 存取自己的路由、未登入存取角色路由、無法 refresh、共用路由、發送訊息、廣播授權、其他已登入端點、呼叫其他角色的路由、重新啟用後恢復、啟用中的使用者不受影響 | 新增 1.1 |
| account-deactivation | 在途請求取得的 token 無法使用 | 新增 1.1 |
| account-deactivation | 停用會員／教練時撤銷 token、重新啟用不發出 token、撤銷失敗時不改變狀態 | 新增 2.1 |
| admin-user-management | 停用啟用中的帳號、啟用停用中的帳號 | 既有 `AdminUserManagementTest::test_admin_toggles_member_active_status`，加上新增 2.2（token 斷言） |
| admin-user-management | 停用/啟用教練帳號、公開列表立即更新／立即恢復（快取清除成功）、快取清除失敗不影響 toggle 結果、清除快取發生在狀態變更 commit 之後、非管理員不能切換帳號狀態 | 新增 2.2 |
| provider-verification | approved 教練的課程正常曝光 | 既有 `DivingOfferVisibilityTest::test_index_includes_verified_provider_offers`、`test_show_returns_verified_provider_offer`、`test_sub_endpoints_work_for_verified_provider_offer`（4.1 確認 fixture 為啟用中） |
| provider-verification | 非 approved 教練的課程不曝光 | 既有測試只涵蓋 unsubmitted；新增 4.4（pending／rejected／無 ProviderProfile × 列表、詳情、時段、評價） |
| provider-verification | provider_id 為 null 的課程不受限 | 既有 `DivingOfferVisibilityTest::test_index_includes_platform_owned_offers_without_provider`（只測列表）；新增 4.4（詳情、時段、評價） |
| provider-verification | 停用教練的課程不曝光 | 新增 4.1 |
| provider-verification | 未通過審核教練課程的新預約被拒絕 | 既有 `BookingLifecycleTest::test_cannot_book_unverified_provider_course_via_schedule_id` |
| provider-verification | 教練被撤銷驗證後既有預約照常 | 既有 `BookingLifecycleTest::test_existing_confirmed_booking_survives_provider_unverification`（聊天、完課）；新增 4.4（評價、新預約被擋） |
| provider-verification | 停用教練課程的新預約被拒絕、教練被停用後既有預約維持原狀（聊天讀寫、pending 逾期失效、confirmed 自動完成、完成後評價） | 新增 4.2 |
| oauth-account-linking | 已綁定的會員再次登入 | 既有 `AuthOAuthTest::test_bound_member_logs_in_again_without_new_rows`；3.1 加上快取寫入的正向對照 |
| oauth-account-linking | Google email 已變更但 id 相同 | 既有 `AuthOAuthTest::test_bound_member_with_changed_google_email_logs_in_as_same_user` |
| oauth-account-linking | 已綁定的使用者不是會員 | 既有 `AuthOAuthTest::test_bound_non_member_is_rejected_with_json_403`；3.1 補「沒有寫入 `oauth_code:` 快取」斷言 |
| oauth-account-linking | 已綁定的會員帳號已停用 | 新增 3.1 |
| oauth-token-exchange | 正確的代碼與 nonce | 既有 `GoogleTokenExchangeTest::test_correct_code_and_nonce_returns_usable_member_token` |
| oauth-token-exchange | 代碼只能使用一次 | 既有 `GoogleTokenExchangeTest::test_code_can_only_be_used_once` |
| oauth-token-exchange | nonce 不符（login CSRF） | 既有 `GoogleTokenExchangeTest::test_wrong_nonce_is_rejected_and_burns_the_code` |
| oauth-token-exchange | 代碼過期 | 既有 `GoogleTokenExchangeTest::test_expired_code_is_rejected` |
| oauth-token-exchange | 代碼對應的使用者已被刪除 | 既有 `GoogleTokenExchangeTest::test_code_is_rejected_when_user_was_deleted` |
| oauth-token-exchange | 代碼對應的使用者角色已不是 member | 既有 `GoogleTokenExchangeTest::test_code_is_rejected_when_user_is_no_longer_member` |
| oauth-token-exchange | 缺少欄位 | 既有 `GoogleTokenExchangeTest::test_missing_fields_return_422_in_project_format` |
| oauth-token-exchange | 各角色呼叫 exchange 的結果只取決於代碼 | 既有 `GoogleTokenExchangeTest::test_invalid_code_is_rejected_for_every_caller_role`、`test_issued_token_belongs_to_code_owner_not_caller` |
| oauth-token-exchange | 代碼對應的使用者已被停用 | 新增 3.2 |
| member-portal-ui | 登入頁的 7 個 Scenario（Email/Password 登入成功、登入失敗、Google OAuth 登入、超過登入頻率限制、email 已被註冊、email 未驗證、帳號已停用） | 前端無測試框架；design「測試例外」涵蓋這 7 個 Scenario，以人工步驟 6.5 逐一判定（本次只新增「帳號已停用」，其餘 6 個為回歸檢查） |
| swagger-auth-supplement | Google OAuth 端點文件化、change-password 端點文件化（三個 role） | 新增 3.5 |

## 1. `active` middleware 與路由（account-deactivation：停用帳號不能存取需要登入的端點）

- [ ] 1.1 [整合測試] 新增 `tests/Feature/AccountDeactivationTest.php`，涵蓋 spec 中這個 requirement 的全部 scenario，並在實作前確認全部失敗（未登入的 401 除外）：
  - 三個角色的停用者以舊 token 存取自己的路由 → 403「帳號已被停用」；未登入 → 401
  - 三個角色的 refresh → 403，且 token 數量不變
  - 共用路由（通知、未讀數、訊息列表）→ 403；發送訊息 → 403，且 `booking_messages` 筆數不變
  - `POST /broadcasting/auth` → 403；未登入 → 401
  - `/user`、`/logout` → 403；`/reviews/{id}/helpful` → 403，且 `review_votes` 筆數不變
  - 三個角色各自的 `POST /api/<role>/logout` 與 `PUT /api/<role>/change-password` → 403，且密碼雜湊不變（證明角色群組內的其他端點也一併受保護）
  - 停用的 provider 呼叫 member 路由 → 403「帳號已被停用」（不是「無權限存取」）
  - 重新啟用後恢復 200；啟用中的使用者不受影響
  - 「在途請求取得的 token 無法使用」：先停用使用者，再直接以 `createToken()` 為其建立新 token（模擬停用前已通過檢查的 refresh 在停用後才完成），以該 token 呼叫自己角色的路由 → 403「帳號已被停用」
- [ ] 1.2 [後端] 新增 `app/Http/Middleware/EnsureActiveUser.php`，並在 `bootstrap/app.php` 註冊 alias `active`（design D1：以 `! $user->is_active` 判斷，沒有使用者時放行）
- [ ] 1.3 [後端] 依 design D1 的表格修改 `routes/api.php`：member／provider／admin 群組、`/reviews/{id}/helpful`、通知、即時訊息、`/logout`、`/user`、`Broadcast::routes` 都加上 `active`，角色群組的順序為 `['auth:sanctum', 'active', '<role>']`。驗證：1.1 全部通過，且既有的 `AdminEndpointAuthTest`、角色授權與即時訊息測試仍然通過

## 2. 停用時撤銷 token（account-deactivation：停用時撤銷全部 token；admin-user-management）

- [ ] 2.1 [整合測試] 在 `AccountDeactivationTest` 補上「停用時撤銷全部 token」的 scenario，並確認在實作前失敗：
  - 停用會員後其 2 個 token 被刪除，其他會員的 token 不受影響
  - 停用教練後其舊 token 得到 401
  - 重新啟用不會發出 token，之後可以正常登入
  - token 刪除拋出例外 → 500，`is_active` 仍為 true，token 數量不變。手法：`AccountStatusService` 把刪除 token 放在 protected 方法 `revokeTokens(User $user)`，測試以 `$this->partialMock(AccountStatusService::class, fn ($m) => $m->shouldAllowMockingProtectedMethods()->shouldReceive('revokeTokens')->andThrow(new RuntimeException()))` 讓它失敗
- [ ] 2.2 [整合測試] 在 `tests/Feature/AdminUserManagementTest.php` 補上 admin-user-management 的 scenario：
  - 會員與教練的 toggle 回應格式維持 `{ status, message, data: { is_active } }`，停用後 token 數量為 0，啟用不發出 token
  - 「快取清除成功」：教練被停用後，原本已快取的公開列表不再包含其課程；重新啟用後課程重新出現（先呼叫一次列表產生快取，再 toggle，再查一次）
  - 「快取清除失敗不影響 toggle 結果」：先呼叫一次列表讓 P 的課程進入快取；以 `$this->partialMock(AccountStatusService::class, fn ($m) => $m->shouldAllowMockingProtectedMethods()->shouldReceive('flushOfferCache')->andThrow(new RuntimeException()))` 只讓清除失敗（快取本身仍可讀寫）。斷言回 200、`is_active` 為 false、token 為 0，並以 `Exceptions::fake()` 斷言例外已被 report；`GET /api/diving-offers/{P 的課程 id}` 回 404（不經列表快取的端點仍立即生效）；接著 `$this->travel(181)->seconds()` 後再查列表，不含 P 的課程（驗證 180 秒上限）。若以 `travel(179)` 查詢仍含 P 的課程，可一併斷言，證明是 TTL 到期而不是其他路徑讓列表更新
  - 「清除快取發生在狀態變更 commit 之後」：請求前記下 `$baseLevel = DB::transactionLevel()`（`RefreshDatabase` 會包一層 transaction）；partial mock `flushOfferCache` 改為 `andReturnUsing` 一個閉包，在閉包內斷言 `DB::transactionLevel() === $baseLevel`、`User::find(P)->is_active` 已是新值，並記錄閉包被呼叫過；停用與啟用各做一次，最後斷言閉包各被呼叫 1 次。若實作在 transaction 內清除快取，閉包內的層數會大於 `$baseLevel` 而失敗
  - 「非管理員不能切換帳號狀態」：對 `PUT /api/admin/members/{id}/toggle-active` 與 `PUT /api/admin/providers/{id}/toggle-active` 各自以 member token、provider token、未帶 token 呼叫 → 403／403／401，且目標帳號的 `is_active` 與 token 筆數不變；admin 呼叫 → 200。實作前這組測試應已通過（既有的 `admin` middleware 已在擋），用來防止之後改路由時遺漏；在回報中註明它不是紅燈測試
- [ ] 2.3 [後端] 新增 `app/Services/AccountStatusService.php`，實作 `toggleActive(User $user): bool`（design D2）：
  - `DB::transaction` 內 `lockForUpdate` 重新讀取並翻轉 `is_active`；切換為停用時在同一個 transaction 內呼叫 protected `revokeTokens()` 刪除全部 token
  - commit 之後，若使用者是 provider，以 try/catch 呼叫 protected `flushOfferCache()`（內容為 `Cache::tags(['diving_offers'])->flush()`），失敗時 `report($e)`
- [ ] 2.4 [後端] `AdminUserController::toggleMemberActive`／`toggleProviderActive` 改為注入並呼叫 `AccountStatusService`；`checkAdmin()`、`findUser()`、404 訊息與回應格式不變。驗證：2.1、2.2 通過，`AdminUserManagementTest` 原有測試仍通過
- [ ] 2.5 [後端] 更新 `app/Docs/AdminApiDoc.php` 兩個 toggle-active 端點的說明：停用會撤銷全部 token；教練另外清除公開課程快取。驗證：在容器中執行 `php artisan l5-swagger:generate` 無錯誤

## 3. Google 登入（oauth-account-linking、oauth-token-exchange、member-portal-ui、swagger-auth-supplement）

- [ ] 3.1 [整合測試] 在 `tests/Feature/AuthOAuthTest.php`。「沒有寫入 `oauth_code:` 快取」一律以被動監聽 `Illuminate\Cache\Events\KeyWritten` 觀測：請求前 `$written = []; Event::listen(KeyWritten::class, function (KeyWritten $e) use (&$written) { $written[] = $e->key; })`（必須以參考捕捉，arrow function 是值捕捉，收集不到），請求後檢查 `$written` 中以 `oauth_code:` 開頭的鍵（登入代碼的快取鍵為 `oauth_code:` + sha256，見 `SocialAuthController::loginCodeCacheKey`）。不使用 `Cache::spy()`：Laravel 的 facade spy 是完整的 Mockery spy，會攔下真實寫入，使後續 exchange 取不到代碼；也不使用 `Event::fake()`，避免擋掉其他事件。快取事件預設開啟（`config/cache.php` 沒有關閉 `events`）：
  - 新增「已綁定的會員帳號已停用」：302 導向含 `/login?error=account_disabled`，不含 `#code=`，token、`users`、`social_accounts` 筆數不變；`$written` 中沒有 `oauth_code:` 開頭的鍵。實作前應失敗（目前會寫入代碼並導向 `#code=`）
  - 既有 `test_bound_non_member_is_rejected_with_json_403` 補上同樣的「沒有 `oauth_code:` 鍵」斷言（回歸保護，實作前應已通過）
  - 正向對照：既有 `test_bound_member_logs_in_again_without_new_rows` 加上同樣的監聽，斷言 `$written` 中恰有 1 個 `oauth_code:` 開頭的鍵；原有的 callback → exchange 流程維持使用真實快取，必須照常通過。用來證明監聽確實觀測得到代碼寫入，負向斷言不是因為觀測不到而假通過
- [ ] 3.2 [整合測試] 在 `tests/Feature/GoogleTokenExchangeTest.php` 新增「代碼對應的使用者已被停用」：產生代碼後停用該會員，exchange 回 401「登入代碼無效或已過期」，`personal_access_tokens` 筆數不變；並確認實作前失敗
- [ ] 3.3 [後端] `SocialAuthController::handleGoogleCallback` 在已綁定分支的角色檢查之後，加上停用檢查 → `redirectToLoginWithError('account_disabled')`；`exchangeGoogleCode` 的失敗條件加上 `! $user->is_active`（design D3）。驗證：3.1、3.2 通過，兩個測試檔的既有測試仍通過
- [ ] 3.4 [前端] `frontend/src/views/LoginView.vue` 的 `OAUTH_ERROR_MESSAGES` 加入 `account_disabled: '此帳號已被停用'`。驗證：`npm --prefix frontend run lint`、`npm --prefix frontend run build` 通過；nonce 的亂數來源以 6.5 的執行期探針驗證（design「測試例外」）；畫面文字依 design「測試例外」以 6.5 的人工步驟驗證
- [ ] 3.5 [後端][整合測試] `app/Docs/AuthSupplementDoc.php` 的 callback 錯誤代碼列表加入 `account_disabled`，exchange 的 401 說明加入「已停用」（swagger-auth-supplement、oauth-token-exchange）。驗證：新增 `tests/Feature/SwaggerDocTest.php`（或加入既有的文件測試），以 `\OpenApi\Generator::scan([app_path()])` 在記憶體中產生文件（不寫入 `storage/api-docs`），斷言 `/auth/google/callback` 的說明同時包含 `oauth_failed`、`oauth_email_exists`、`oauth_email_unverified`、`account_disabled` 四個代碼；另以 OpenAPI 物件逐欄斷言兩個 Scenario 的文件契約：
  - `GET /auth/google/redirect`：query 參數 `nonce` 為 `required=true`，schema `pattern` 為 `^[0-9a-f]{64}$`；有 302 回應，其說明包含 `oauth_failed`；operation 說明包含「瀏覽器直接導航」與「不是 XHR」
  - `GET /auth/google/callback`：有 302 回應；說明包含 `#code=` 與 `/login?error=`
  - `POST /auth/google/exchange`：requestBody 的 `required` 含 `code`、`nonce`；operation 沒有 `security`（或為空），即不需 bearerAuth；回應契約：
    - 200：schema 有 `status`（boolean）與 `data`，`data` 有 `token`（string）
    - 401：schema 有 `status`（boolean）與 `message`，`message` 的 example 為「登入代碼無效或已過期」；回應說明包含「已停用」
    - 422：schema 有 `status`、`message`、`errors`
    - 429：存在，說明包含「頻率限制」
  - `PUT /member/change-password`、`/provider/change-password`、`/admin/change-password`：各自的 `security` 含 `bearerAuth`；requestBody 的 `required` 等於 `current_password`、`password`、`password_confirmation`；有 422 回應
  - 這些斷言屬於本任務的 [整合測試] 部分。實作前，callback 代碼的斷言因缺少 `account_disabled`、exchange 401 說明的斷言因缺少「已停用」而失敗；其他斷言是既有文件的回歸保護，不是紅燈測試，在回報中註明

## 4. 停用教練的課程（provider-verification）

- [ ] 4.1 [整合測試] 在 `tests/Feature/DivingOfferVisibilityTest.php` 新增「停用教練的課程不曝光」：approved 但 `is_active=false` 的教練，其課程不在列表中，詳情、時段、評價回 404；並確認實作前失敗。既有的 approved、非 approved、`provider_id` 為 null 的測試保持通過，並確認「approved 教練的課程正常曝光」的 fixture 教練為 `is_active=true`，且斷言列表非空
- [ ] 4.2 [整合測試] 在預約測試（`tests/Feature/BookingLifecycleTest.php` 或既有的預約可見性測試所在檔案）新增：
  - 「停用教練課程的新預約被拒絕」：422「此課程目前不開放預約」，不建立 Booking，`current_participants` 不變；並確認實作前失敗
  - 「教練被停用後既有預約維持原狀」，前置條件一律是「教練 P 已被停用」（以 admin toggle 端點停用，不直接改欄位）：
    - 停用當下 confirmed 與 pending 預約狀態不變；會員對 confirmed 那筆 GET 聊天 → 200，POST 留言 → 201 且 `booking_messages` 多 1 筆
    - pending 預約 `created_at` 設為 49 小時前，執行 `app:expire-pending-bookings` → expired
    - confirmed 預約的時段日期設為昨天，執行 `app:complete-finished-bookings` → completed；接著會員 `POST /api/member/reviews` 評價該課程 → 201，`reviews` 多 1 筆
    - 這組斷言在實作前應已通過（排程、聊天、評價都不檢查教練狀態），屬回歸保護，用來防止之後在這些路徑加上 `active` 或可見性檢查時誤傷既有預約；在回報中註明不是紅燈測試
- [ ] 4.3 [後端] 修改 `DivingOffer::scopeVisibleToPublic`，加上教練 `is_active = true` 的條件；修改 `MemberBookingController::store` 的 Layer 1 條件（design D4）。驗證：4.1、4.2、4.4 通過，`DivingOfferListingTest`、`DivingOfferCacheTest`、預約相關測試仍通過
- [ ] 4.4 [整合測試] 補齊既有 provider-verification Scenario 的語意覆蓋（屬回歸保護，實作前應已通過，不是紅燈測試，在回報中註明；若實作前就失敗，代表既有行為與 spec 不符，先停下回報）：
  - 「非 approved 教練的課程不曝光」：在 `DivingOfferVisibilityTest` 以 data provider 對 pending、rejected、沒有 ProviderProfile 三種教練各建立一門課程，斷言列表不含該課程（同時建立一門 approved 課程並斷言列表非空，避免空列表假通過），詳情、時段、評價皆回 404
  - 「provider_id 為 null 的課程不受限」：平台自有課程的詳情回 200 且 `data.title` 相符，時段、評價回 200
  - 「教練被撤銷驗證後既有預約照常」：在 `BookingLifecycleTest` 延伸既有情境，完課後會員以 `POST /api/member/reviews` 對該預約送出評價 → 201，`reviews` 多 1 筆；會員再對同一課程的另一個時段送出新預約 → 422「此課程目前不開放預約」，不建立 Booking

## 5. 整體驗證

- [ ] 5.1 [整合測試] 在容器中執行完整的 `php artisan test`，全部通過，且沒有被跳過的測試
- [ ] 5.2 [後端] 對本次改到的 PHP 檔案逐檔執行 `./vendor/bin/pint --test`；有格式變動時另開 `style:` commit
- [ ] 5.3 [後端] 執行 `./vendor/bin/phpstan analyse --memory-limit=1G` 通過，不新增 ignore，也不重新產生 baseline
- [ ] 5.4 [後端] 執行 `composer audit --abandoned=ignore` 與 `npm --prefix frontend audit --audit-level=high`，沒有新的漏洞
- [ ] 5.5 [後端] `openspec validate enforce-account-deactivation --strict` 通過
- [ ] 5.6 [整合測試] PR 描述必須包含以下各點，缺一不可：
  - 並發 toggle 的 `lockForUpdate` 序列化只在 SQLite 上測試，未在 MySQL 驗證
  - 正式環境的 `CACHE_STORE` 必須是 redis（`Cache::tags` 需要）；請使用者在 VPS 自行確認，不讀 `.env`
  - merge 前的唯讀預檢 SQL：`SELECT role, COUNT(*) FROM users WHERE is_active = 0 GROUP BY role;`，結果應為 0 列
- [ ] 5.7 [後端] 逐一確認 `AuthController` 中所有 `createToken` 呼叫點：登入類已檢查 `is_active`，註冊類只會建立 `is_active=true` 的新帳號，refresh 由 `active` middleware 保護；若有其他自動登入路徑（例如重設密碼後登入），一併確認並在回報中列出

## 6. 部署後人工驗證（正式環境，由使用者執行）

- [ ] 6.1 以測試會員登入後，由管理員停用該會員：原本開著的頁面下一個請求會被登出，再以密碼登入顯示「帳號已被停用」
- [ ] 6.2 以 Google 綁定的測試會員重複 6.1：Google 登入後回到登入頁，顯示「此帳號已被停用」
- [ ] 6.3 停用一位測試教練：公開課程列表立即不顯示其課程，直接開啟課程詳情頁得到「找不到」；重新啟用後恢復顯示
- [ ] 6.4 重新啟用 6.1、6.2 的測試會員，確認可以正常登入
- [ ] 6.5 以瀏覽器開啟 `/login?error=account_disabled`，畫面顯示「此帳號已被停用」；`/login?error=oauth_email_exists`、`/login?error=oauth_email_unverified` 仍顯示原本的提示；開啟 `/login?error=unknown_code` 不顯示任何提示；以錯誤密碼登入顯示錯誤訊息且不跳轉、以正確密碼登入導向 `/courses`、Google nonce 執行期探針：開啟登入頁後，在 DevTools 的 Network 與 Console 都勾選 Preserve log，於 Console 執行 `const o = crypto.getRandomValues.bind(crypto); crypto.getRandomValues = a => { const r = o(a); console.log('nonce-probe', r.constructor.name, r.length, Array.from(r, b => b.toString(16).padStart(2, '0')).join('')); return r }`，再點擊「以 Google 登入」。判定：Console 恰有一行 `nonce-probe Uint8Array 32 <hex>`；Network 中第一個請求為後端 `/api/auth/google/redirect?nonce=<值>`，`<值>` 與 `<hex>` 完全相同（證明導向網址的 nonce 就是密碼學亂數 API 這次產生的 32 bytes，改用其他亂數來源時兩者不會相同或不會出現探針輸出）；按上一頁回到登入頁，DevTools Application → Session Storage 中 `oauth_nonce` 也與 `<值>` 相同（OAuth 流程可在 Google 頁面中止）；以正確密碼登入後 Session Storage 有 `token`；於本機環境以測試帳號在 1 分鐘內送出第 11 次登入，畫面顯示頻率限制的錯誤訊息（不在正式環境做，避免觸發帳號鎖定）（可在部署前以本機 `npm --prefix frontend run dev` 先做一次）

## Workflow follow-up

- 第 6 組的正式環境驗證完成後，再歸檔這個變更（歸檔獨立成一個 PR）。
