# CFDivePlatform 資安審查：修改待辦

> 審查日期：2026-12-21（master `679d07a`）
> 範圍：後端授權與 IDOR、認證、Reverb 廣播、輸入驗證與 mass assignment、檔案上傳、注入、前端、資訊洩漏、商業邏輯、基礎設施與供應鏈。
> 方法：**以靜態審查為主**。逐檔閱讀 `routes/api.php`、`routes/channels.php`、`routes/web.php`、`bootstrap/app.php`、全部 18 個 API Controller、3 個角色 middleware、`app/Broadcasting`、`app/Events`、`app/Models`、`app/Traits`、`config/{sanctum,cors,session,sentry,reverb,l5-swagger,auth_lockout}.php`、`Dockerfile`、`docker-compose.yml`、`docker/`、`frontend/` 的 Axios／Echo／OAuth callback／聊天元件、`.gitea/workflows/`、`.github/workflows/`，並對照 `openspec/specs/`。
> 實際執行的指令：
> - `composer audit --locked`：在 `cfdive-test-gd` 容器（PHP 8.4.29、Composer 2.11.4）內執行，vendor 來自 `cfdive-vendor` volume
> - `npm --prefix frontend audit --omit=dev`：用本機 Node 22.15.1 執行
>
> 沒有執行 `php artisan test`，也沒有對任何外部或正式環境發送請求。
> 未涵蓋與原因：
> - 正式環境 `.env` 的實際值、NPM 的標頭設定、Gitea 的使用者與 fork PR 設定、VPS 的記憶體與 php-fpm `pm.max_children`：依限制不讀取，也不連線。相關項目都標為「疑似」，並在第 6 節附上確認指令。
> - `app/Console/Commands` 與 Notification 類別只確認了沒有 raw SQL、沒有未跳脫輸出，沒有逐行審查業務邏輯。
> - 沒有做動態測試，PoC 都是根據程式碼路徑推導出來的。
> 實作原則：以下每一項只要涉及行為變更，都必須先走 OpenSpec，AC 對應測試後才可實作（CLAUDE.md）。

---

## 1. 總覽

| # | 嚴重度 | 信心 | 項目 | 是否走 OpenSpec | 建議 change 名稱 |
|---|--------|------|------|----------------|------------------|
| S1 | 🔴 高 | 已確認 | 停用帳號（`is_active=false`）無法真正停權：舊 token、refresh、Google 登入、廣播頻道與公開課程都不受影響 | 是 | `enforce-account-deactivation` |
| S2 | 🔴 高 | 已確認 | Google OAuth 以 email 自動綁定既有帳號，可預先佔用帳號後接管（pre-account takeover） | 是 | `harden-oauth-account-linking`（✅ 2026-12-21 已修復，PR #100/#101） |
| S3 | 🟡 中 | 已確認 | `GET /api/admin/check-member|check-provider/{id}` 回傳 `password_hash` | 是（小） | `remove-password-hash-exposure`（✅ 2026-12-21 已修復，PR #90/#91） |
| S4 | 🟡 中 | 已確認 | 帳號鎖定可被拿來鎖死他人帳號（DoS），且 423 回應與耗時差異可用來列舉帳號（**規格本身有缺陷**） | 是 | `harden-account-lockout` |
| S5 | 🟡 中 | 已確認 | 評價資格可由教練自行製造（手動 complete 沒有時間限制），加上無 email 驗證，可用分身灌評價與投票（**規格本身有缺陷**） | 是 | `restrict-manual-booking-completion` |
| S6 | 🟢 低 | 已確認 | `test.yml` 在 `pull_request` 時跑在部署用的 self-hosted host 模式 runner 上（可存取 docker socket 與正式環境目錄）；目前只有本人能發 PR（2026-12-21 確認，已關閉 OpenID 自助註冊） | 否（CI 設定）＋ 文件 | — |
| S7 | 🟡 中 | 疑似 | 圖片上傳只限制檔案大小、不限制像素，GD 解碼可耗盡記憶體（decompression bomb），且上傳端點沒有 rate limit | 是（小） | `limit-image-dimensions` |
| S8 | 🟢 低 | 已確認 | 密碼與 token 生命週期：密碼最短 6 碼、改密碼不撤銷其他 token、改 email 不需目前密碼、admin 登入沒有鎖定與 email 正規化 | 是 | 可併入 `harden-account-lockout` |
| S9 | 🟢 低 | 已確認 | OAuth 前端 callback 接受任意 `#token=`，可被誘導登入攻擊者帳號（login CSRF） | 是（小） | 併入 `harden-oauth-account-linking`（✅ 2026-12-21 已修復，PR #100/#101） |
| S10 | 🟢 低 | 已確認 | Google access／refresh token 明文存放，且申請了用不到的 offline 權限 | 是（小） | 併入 `harden-oauth-account-linking`（✅ 2026-12-21 已修復，PR #100/#101） |
| S11 | 🟢 低 | 已確認 | 多個文字欄位沒有長度上限（評價、課程描述、教練資料） | 是（小） | `add-text-length-limits` |
| S12 | 🟢 低 | 疑似 | php-fpm（`app:9000`）加入外部 `proxy_net`，Redis 沒有密碼 | 否（compose 設定） | — |
| S13 | 🟢 低 | 疑似 | 後端與前端 nginx 都沒有安全標頭（CSP、X-Frame-Options、nosniff 等） | 否（nginx 設定） | — |
| S14 | 🟢 低 | 已確認 | 前端正式相依有 11 個 high 等級的 npm advisory（多數只影響 Node／SSR 路徑） | 否（升版） | — |
| S15 | ⚪ 資訊 | 已確認 | 資訊揭露類：Swagger UI 公開、`/health` 揭露內部元件狀態、log 寫入 email | 視範圍 | — |
| S16 | ⚪ 資訊 | 已確認 | 基礎設施強化：容器以 root 執行、未鎖版本的 build 來源、Reverb origin 與 rate limit、部署不等測試結果、`SESSION_SECURE_COOKIE` 未設定 | 否 | — |

統計：嚴重 0、高 2、中 4、低 8、資訊 2（S6 於 2026-12-21 經 VPS 確認後由「中／疑似」改為「低／已確認」）。

**審查後確認無問題（或已生效）的項目**：見第 7 節。

---

## S1　停用帳號無法真正停權

**現況（證據）**
- `is_active` 只在三個密碼登入端點檢查：`app/Http/Controllers/API/AuthController.php:356`、`:626`、`:882`。
- 角色 middleware 只檢查角色，沒有檢查 `is_active`：`app/Http/Middleware/EnsureMember.php`、`EnsureProvider.php`、`EnsureAdmin.php`
  ```php
  if (! $request->user() || ! $request->user()->isMember()) { ... 403 }
  ```
- 停用時沒有撤銷 token：`app/Http/Controllers/API/AdminUserController.php:72-73`、`:127-128`
  ```php
  $user->is_active = !$user->is_active;
  $user->save();
  ```
- 持有舊 token 的使用者可以一直 refresh，換到新的 7 天 token：`AuthController.php:1066-1080`（`refreshMember`），provider／admin 的 refresh 端點相同。
- Google 登入完全沒有檢查 `is_active`：`app/Http/Controllers/API/SocialAuthController.php:57-67`、`:72-80`，`:122` 直接發 token。
- 共用路由（通知 `routes/api.php:154`、即時訊息 `:166-168`）、`/api/user`、`/api/broadcasting/auth`（`:21`）都只掛 `auth:sanctum`。
- 公開課程的可見性只看審核狀態，不看帳號是否停用：`app/Models/DivingOffer.php:61-67`（`scopeVisibleToPublic`）。

**攻擊情境／PoC**
1. 管理員停用違規教練：`PUT /api/admin/providers/42/toggle-active` → `{"status":true,"message":"帳號已停用"}`
2. 教練繼續用原本的 token：
   ```
   POST /api/provider/refresh
   Authorization: Bearer <舊 token>
   → 200 {"status":true,"data":{"token":"<新 token>"}}
   PUT /api/provider/bookings/7/confirm  → 200
   POST /api/bookings/7/messages {"type":"text","content":"..."}  → 201
   ```
3. 被停用的會員改用 Google 登入：`GET /api/auth/google/callback?...` → 302 `/auth/callback#token=...`，登入成功。
4. 被停用教練的課程仍然出現在 `GET /api/diving-offers`，也仍然可以被預約（`MemberBookingController.php:54` 只檢查 `is_verified`）。

**影響**
管理員對濫用帳號（騷擾學員、詐騙教練）唯一的處置手段實際上無效。停用後，對方最長可以靠 refresh 無限期續用，會員還能直接用 Google 重新登入。這是「程式不符規格意圖」：`admin-user-management` 規格定義了停用，但沒有寫出停用後的效果（規格不完整）。

**建議修改**
1. 新增 `app/Http/Middleware/EnsureActiveUser.php`：`$request->user()?->is_active === false` 時，回 `{status:false, message:"帳號已被停用"}` 與 403。在 `bootstrap/app.php` 註冊 alias `active`。
2. `routes/api.php`：所有 `auth:sanctum` 群組（member、provider、admin、通知、即時訊息、`/reviews/{id}/helpful`、通用 `/logout`、`/user`、`Broadcast::routes`）都改成 `['auth:sanctum', 'active', ...]`。只有通用 `/logout` 可以考慮不掛，讓被停用者仍能登出。
3. `AdminUserController::toggleMemberActive`／`toggleProviderActive`：停用時執行 `$user->tokens()->delete()`。業務邏輯建議抽成 `app/Services/AccountStatusService`，不要再擴大 Controller。
4. `SocialAuthController::handleGoogleCallback`：取得 `$user` 後檢查 `is_active`，未啟用時導向 `/login?error=account_disabled`，不要回 JSON。
5. `DivingOffer::scopeVisibleToPublic`：provider 分支加上 `whereHas('provider', fn ($q) => $q->where('is_active', true))`。`MemberBookingController::store` 第 1 層檢查同樣要加上教練是否啟用。修改後要清除 `Cache::tags(['diving_offers'])`，`toggleProviderActive` 也要 flush。

**驗收與測試**（新增 `tests/Feature/AccountDeactivationTest.php`）
| 情境 | member（停用） | provider（停用） | admin（停用） | 未登入 |
|------|---------------|-----------------|--------------|--------|
| 用停用前的 token 呼叫自己角色的路由（`/member/profile`、`/provider/offers`、`/admin/stats`） | 403 | 403 | 403 | 401 |
| `POST /{role}/refresh` | 403 | 403 | 403 | 401 |
| `GET /api/notifications`、`GET /api/bookings/{id}/messages` | 403 | 403 | 403 | 401 |
| `POST /api/broadcasting/auth` | 403 | 403 | 403 | 401（或 403） |

- 停用後 `personal_access_tokens` 裡該使用者的 token 數量為 0。
- 被停用的會員走 Google callback，會導向 `error=account_disabled`，而且沒有新增 token。
- 教練停用後，其課程不會出現在 `GET /api/diving-offers` 與 `/{id}`，`POST /member/bookings` 對其時段回 422。
- 重新啟用後，上述行為全部恢復（確認測試在業務邏輯被改掉時會失敗）。

**影響的 spec**：`admin-user-management`（補上停用效果的 Requirement）、`role-authorization`、`oauth-state-validation`（或 OAuth 相關規格）、`diving-offers-api`、`token-refresh`、`user-presence`／`booking-chat`。

- [ ] 新增 `EnsureActiveUser` middleware 並套用到所有已登入路由群組與 `Broadcast::routes`
- [ ] 停用時撤銷全部 token
- [ ] OAuth callback 檢查 `is_active`
- [ ] 公開課程與預約排除停用教練，並清除快取
- [ ] 四角色測試、OAuth 測試、可見性測試
- [ ] 同步 spec 與 Swagger（`app/Docs/`）的 403 回應

---

## S2　Google OAuth 以 email 自動綁定既有帳號（pre-account takeover）

> ✅ **已修復（2026-12-21）**：OpenSpec change `harden-oauth-account-linking`（PR #100 規劃、#101 實作）採方案 A：同 email 的既有帳號不再自動綁定（導向 `oauth_email_exists`），只接受 `email_verified === true`；以 `tests/Feature/AuthOAuthTest.php` 驗證。

**現況（證據）**
- 註冊不做 email 驗證，註冊成功後立即發 token：`AuthController.php:264-311`。整個專案沒有 email 驗證或密碼重設的路由。
- Google callback 找不到 social account 時，會直接用 email 綁定到既有帳號，沒有檢查 Google 的 `email_verified`，也沒有檢查本地帳號是否已驗證 email：`SocialAuthController.php:69-80`、`:103-118`
  ```php
  $user = User::where('email', $googleUser->getEmail())->first();
  if ($user) { if ($user->role !== 'member') { ...403 } }
  ...
  $socialAccount = SocialAccount::create($socialAccountData);   // 綁到既有帳號
  ```

**攻擊情境／PoC**
1. 攻擊者知道受害者會用 `victim@gmail.com` 的 Google 帳號登入，但對方尚未在平台註冊。
2. 攻擊者先註冊：
   ```
   POST /api/member/register
   {"name":"x","email":"victim@gmail.com","password":"Attacker#1","password_confirmation":"Attacker#1"}
   → 201
   ```
3. 受害者之後用 Google 登入 → callback 找到同 email 的帳號 → 綁定並登入。受害者以為這是自己的新帳號，開始預約、填電話、聊天。
4. 攻擊者隨時可以用 `POST /api/member/login` 加上自己設定的密碼登入同一個帳號，讀取預約、聊天紀錄與電話（`GET /api/member/bookings`、`/api/bookings/{id}/messages`、`/api/member/profile`），也可以取消預約。

**影響**
這是帳號接管：會員的個資、預約與對話全部外洩，攻擊者也能代為操作。前提是受害者事後使用 Google 登入，而攻擊者對任何還沒註冊的 email 都能先下手。

**建議修改**（2026-12-21 決定採用**方案 A**）
- **方案 A（建議，最保守）**：遇到 email 相同、但尚未綁定的既有帳號時**不自動綁定**，導向 `/login?error=oauth_email_exists`，提示使用者先用密碼登入，之後再從個人頁面主動綁定。主動綁定需要另開一個已登入的端點，可以列為後續 change。
- **方案 B**：自動綁定前先撤銷該帳號所有 token，並把密碼重設為隨機值（`Hash::make(Str::random(40))`），確保只有能證明擁有 Google 帳號的人保有存取權。缺點是合法使用者原本的密碼會失效，需要搭配通知。
- 兩個方案都要做到：
  - 檢查 `$googleUser->user['email_verified'] === true`，否則拒絕。
  - 將 email 正規化後再比對（`NormalizesEmail`）。
- 長期作法：補上 email 驗證流程（`MustVerifyEmail`），未驗證的帳號不能被用來綁定。

**驗收與測試**（擴充 `tests/Feature/AuthOAuthTest.php`）
- 已存在同 email 的密碼帳號（沒有 social account），用 Google callback 登入：
  - 方案 A：導向 `error=oauth_email_exists`，`social_accounts` 沒有新增，也沒有發 token。
  - 方案 B：導向成功，該使用者舊 token 數量為 0，舊密碼無法再登入。
- `email_verified=false` 的 Google 使用者：導向錯誤頁，不建立任何帳號。
- 已綁定的 social account 照常登入（迴歸測試）。
- provider／admin 的 email 走 Google 登入：仍然被拒絕（迴歸測試）。

**影響的 spec**：`oauth-state-validation`（或新增 `oauth-account-linking`）、`auth-test-coverage`。

- [ ] 決定採用方案 A 或 B
- [ ] 檢查 `email_verified`，並在比對前正規化 email
- [ ] 測試與 spec
- [ ] 評估是否另開 change 補 email 驗證

---

## S3　admin 查詢端點回傳 `password_hash`

> ✅ **已修復（2026-12-21）**：OpenSpec change `remove-password-hash-exposure`（PR #90 規劃、#91 實作）移除回應中的 `password_hash`，並以 `tests/Feature/AdminCheckUserTest.php` 驗證；端點本身保留。

**現況（證據）** `AuthController.php:62-68`（`checkUser`，供 `routes/api.php` 的 `/admin/check-member/{id}`、`/admin/check-provider/{id}` 使用）
```php
'password_hash' => $targetUser->password, // 已經加密的密碼
```

**攻擊情境／PoC**
取得 admin token 後（例如 M4 的 localStorage token 被 XSS 或惡意擴充套件讀走），可以逐一列舉使用者的密碼雜湊：
```
for id in 1..N: GET /api/admin/check-member/{id}  → data.password_hash = "$2y$12$..."
```
接著離線暴力破解。密碼最短只要 6 碼（S8），破解成本低，破出的密碼還可以拿去其他網站做撞庫。

**影響**
admin token 外洩時，影響會從「平台內資料」擴大成「使用者在其他網站的帳號」。雜湊沒有任何業務用途，`User::$hidden` 原本就隱藏 `password`，這裡等於刻意繞過了隱藏設定。

**建議修改**
- 刪除 `password_hash` 欄位。
- 這兩個端點的功能與 `GET /admin/members/{id}`、`/admin/providers/{id}`（`AdminUserController`）重複，建議直接棄用並移除路由，前端改呼叫後者。移除前先確認前端是否還在使用（`grep check-member frontend/src`）。

**驗收與測試**
- `GET /api/admin/check-member/{id}` 的回應 JSON 不包含 `password`、`password_hash` 這兩個 key。如果決定移除路由，則改為驗證回 404。
- 四角色：admin 200（或路由已移除時 404）、member 403、provider 403、未登入 401。

**影響的 spec**：`admin-user-management`、`swagger-admin-api`。

- [ ] 移除欄位或路由
- [ ] 測試 `assertJsonMissingPath('data.password_hash')`
- [ ] 同步 Swagger

---

## S4　帳號鎖定可被用來 DoS，且可列舉帳號（規格本身有缺陷）

**現況（證據）**
- 鎖定的 key 只以 email 為單位，與來源無關：`AuthController.php:138-157`（`login_failures:{role}:{email}`）。
- 只有帳號存在時才累計失敗次數，第 5 次回 423：`AuthController.php:343-354`（provider 在 `:613-624`）
  ```php
  if (!$user || !Hash::check(...)) {
      if ($user) { $count = $this->recordLoginFailure(...); if ($count >= max) return 423; }
      return 401;
  }
  ```
- 只有帳號存在時才會執行 `Hash::check`（bcrypt），因此回應時間有明顯差異。
- 註冊端點沒有 throttle（`routes/api.php:30`、`:66`），而 `unique:users` 的 422 訊息會直接透露 email 是否已註冊。
- 規格 `openspec/specs/account-lockout/spec.md:30-38` 明確規定「帳號存在，第 5 次失敗 → 423」，「帳號不存在」則永遠回 401。這是**規格本身的安全缺陷**：同一份規格一方面要求「防帳號枚舉」，另一方面又規定了能分辨帳號是否存在的行為。

**攻擊情境／PoC**
- **列舉**：對同一個 email 送 5 次錯誤密碼，第 5 次回 423 表示帳號存在，一直回 401 表示不存在。也可以比較單次回應時間，存在的帳號會多出約數十毫秒。
- **鎖死特定帳號**：
  ```
  for i in 1..5: POST /api/provider/login {"email":"coach@example.com","password":"x"}
  → 第 5 次 423，之後 15 分鐘內本人用正確密碼也回 423
  ```
  每 15 分鐘重做一次，就能持續鎖住對方。單一 IP 每分鐘可以送 10 次，也就是每分鐘鎖住 2 個帳號。如果 F1 的 `trustProxies('*')` 讓 IP 可以偽造，速率實際上沒有上限。

**影響**
可以針對特定教練，在旺季讓對方無法登入確認預約，造成營收損失。也能大量確認哪些 email 已經註冊，用於撞庫或釣魚。

**建議修改**
1. 鎖定的 key 改成同時考慮帳號與來源，例如 `login_failures:{role}:{email}:{ip}`，另外保留一個門檻高很多的帳號全域計數（例如 50 次）作為撞庫防護。這樣攻擊者無法用自己的 IP 鎖住別人。IP 可信度依賴 F1 修正 `trustProxies`，兩者要一起處理。
2. 不存在的帳號也要累計失敗次數並回 423，讓兩種情況的行為一致。要注意 Redis 會因此多出 key，必須搭配 TTL，並確認 F1 的 `maxmemory`。
3. 帳號不存在時，對一個固定的假雜湊執行 `Hash::check`，讓回應時間一致。
4. 註冊端點加上 `throttle`（例如 `throttle:5,1`）。email 重複造成的列舉是業界常見的取捨，可以記錄為已知風險，或改成統一的訊息。
5. 修改 `account-lockout` 規格的 Response Semantics 表格。

**驗收與測試**（擴充 `tests/Feature/AuthLockoutTest.php`）
- 從 IP A 對帳號送 5 次錯誤密碼之後，IP B 用正確密碼登入仍然得到 200。
- 不存在的 email 連續送 5 次，第 5 次得到的 status 與 body 結構，和存在帳號的第 5 次相同。
- 同一個 IP 連續註冊超過門檻時回 429。

**影響的 spec**：`account-lockout`、`login-rate-limiting`、`auth-test-coverage`。

- [ ] 修改規格（先決定鎖定的維度）
- [ ] 鎖定 key 加上來源，並保留全域上限
- [ ] 讓不存在帳號的回應行為與耗時一致
- [ ] 註冊端點加 throttle
- [ ] 測試

---

## S5　評價資格可由教練自行製造（規格本身有缺陷）

**現況（證據）**
- 教練可以在任何時間把 confirmed 預約標成完成，沒有檢查課程日期：`app/Http/Controllers/API/ProviderBookingController.php:124-142`；admin 端在 `AdminBookingController.php:32-43`。
- 評價資格只看是否有 completed 預約：`ReviewController.php:110-113`。
- `MemberBookingController::store` 沒有檢查時段日期是否已過（`:41-63` 只檢查 `status === Open` 與名額），公開列表雖然會過濾過期時段，但直接傳 `schedule_id` 就能繞過。
- 註冊不需要 email 驗證，也沒有 throttle（見 S2、S4），可以大量建立會員分身。
- `openspec/specs/review-lifecycle/spec.md:98-103` 規定「Provider 或 Admin SHALL 能手動將 confirmed 預約標記為 completed，讓 Member 可立即評價」。但 `booking-lifecycle/spec.md:38` 寫的是「Scheduler 課程後自動」。兩份規格互相衝突，而前者**本身就是安全缺陷**。

**攻擊情境／PoC**
1. 教練註冊多個會員分身，用分身預約自己的課程：`POST /api/member/bookings {"schedule_id":X,"participants":1}` → 201。
2. 教練確認並立即完成：`PUT /api/provider/bookings/{id}/confirm` → 200；`PUT /api/provider/bookings/{id}/complete` → 200（當下還沒上課）。
3. 分身評價：`POST /api/member/reviews {"diving_offer_id":Y,"rating":5,"comment":"..."}` → 201，課程的 `rating` 被拉高。
4. 分身也可以對競爭對手的評價投票，或替自己的評價灌「有幫助」（`POST /api/reviews/{id}/helpful`）。

**影響**
評價系統是媒合平台的核心信任機制，而它可以被教練自行操縱。這會影響學員的選擇，並構成對其他教練的不公平競爭。

**建議修改**
1. `ProviderBookingController::complete`：只有在課程開始時間已經過去時才允許完成（`scheduled_date + start_time <= now()`），否則回 422 `{status:false, message:"課程尚未開始，無法標記完成"}`。邏輯建議抽到 `BookingService`，與 M2 一併處理。admin 端可以保留例外，但要留下操作紀錄。
2. `MemberBookingController::store`：拒絕已經過去的時段（422）。
3. 評價資格加上條件：completed 預約的課程日期已過（與第 1 點雙重保險）。
4. 中期作法：完成 S2 的 email 驗證之後，再要求必須驗證過 email 才能評價與投票。
5. 修改 `review-lifecycle` 規格，讓它與 `booking-lifecycle` 一致。

**驗收與測試**（擴充 `BookingLifecycleTest`、`ReviewTest`）
- 未來時段的 confirmed 預約：provider complete 回 422，status 維持 confirmed。
- 已過去時段：provider complete 回 200。
- `POST /member/bookings` 使用已過期的 `schedule_id`：回 422。
- 四角色（complete 端點）：provider（擁有者）依時間判斷、其他 provider 403、member 403、admin 403（provider 路由）、未登入 401。

**影響的 spec**：`review-lifecycle`、`booking-lifecycle`、`review-voting`、`swagger-provider-api`。

- [ ] 先釐清兩份規格的衝突並修改規格
- [ ] complete 加上時間檢查
- [ ] 預約時拒絕過期時段
- [ ] 測試

---

## S6　CI 在 PR 時跑在部署用的 self-hosted runner（低，已確認）

> **2026-12-21 VPS 確認結果**
> - `gitea-act-runner` 的掛載：`/var/run/docker.sock`、`/root/myproject`（**整個目錄**，所以包含其他專案的 `.env`）、`/root/gitea-act-runner`。條件成立。
> - Gitea 只有本人一個帳號，沒有協作者；repo 是公開的；`DISABLE_REGISTRATION = true`。
> - 發現 `ENABLE_OPENID_SIGNUP = true`：一般註冊雖然關閉，但仍有可能透過 OpenID 自行建立帳號。**已改為 `false` 並重啟**（備份為 `app.ini.bak-20261221`）。`ENABLE_OPENID_SIGNIN` 仍是 `true`，只能讓既有帳號登入，不能建立新帳號。
> - 結論：外人目前無法建立帳號，也就無法 fork 或發 PR，所以嚴重度降為**低**。殘餘風險是本人的 Gitea 帳號或 token 外洩（管理員尚未開 2FA，見既有決定）。**新增任何協作者或開放註冊前，必須先完成下方的修改。**

**現況（證據）**
- `.gitea/workflows/test.yml`：`on: pull_request` 搭配 `runs-on: self-hosted`。
- `.gitea/workflows/deploy.yml` 使用同一個標籤，並直接 `cd /root/myproject/CFDivePlatform` 執行 `docker compose`。代表這個 runner 是 host 模式，可以存取 docker socket 與正式環境目錄（包含 `.env`）。記憶中的 runner 設定也確認它只有 `self-hosted:host` 這一個標籤。
- PR 的 workflow 檔案取自 PR 分支本身，所以發 PR 的人可以任意改寫要執行的指令。`composer install` 與 `php artisan test` 也會執行 PR 帶進來的程式碼。

**攻擊情境／PoC**
只要能對這個 repo 發 PR（協作者，或在 Gitea 允許 fork PR 執行 workflow 的情況下的任何帳號），就能在 PR 裡修改 `test.yml`：
```yaml
- run: cat /root/myproject/CFDivePlatform/.env; docker run -v /:/host alpine ...
```
這樣就能取得正式環境的密鑰，並透過 docker socket 取得主機的 root 權限。

**影響**：如果條件成立，結果是整台 VPS 失守。之所以列為「疑似」，是因為目前 Gitea 已關閉註冊（見記憶 `vps_security_2026-10`），實際風險取決於有哪些帳號能發 PR，以及 Gitea 對 fork PR 的設定。

**建議修改**
- 測試改用與部署分開的 runner：可以另外註冊一個只帶容器標籤、沒有掛 docker socket 的 runner。如果暫時做不到，`test.yml` 先移除 `pull_request` 觸發，只在 push 時執行。
- 在 Gitea 確認「fork PR 的 workflow 需要核准」已經開啟。
- 部署 workflow 改成 `needs` 測試通過才執行，或在部署前先跑測試（見 S16）。

**驗收**：在第 6 節的 VPS 指令中確認 runner 的掛載與 Gitea 設定。修改後，從 fork 發的 PR 不會在 host runner 上執行。

**影響的 spec**：無（CI）。需要同步 `docs/` 中與 runner 有關的說明。

- [ ] 確認 Gitea 使用者清單與 fork PR 設定
- [ ] 把測試 runner 與部署 runner 分開，或移除 PR 觸發

---

## S7　圖片上傳的資源耗盡（疑似）

**現況（證據）**
- 驗證只限制檔案大小，沒有限制像素：
  - `CourseImageController.php:20`：`'image' => 'required|image|mimes:jpg,jpeg,png,webp|max:10240'`
  - `ProviderVerificationController.php:35`：同上
  - `BookingMessageController.php:107-109`：`mimes:jpg,jpeg,png,gif,webp|max:10240`
- 圖片在驗證之後會被 GD 完整解碼：`app/Traits/CompressesImages.php:20`（`$manager->read($file)`）、`BookingMessageController.php:111-112`。
- `docker/php/local.ini`：`memory_limit=512M`、`max_execution_time=600`。`docker/nginx/conf.d/app.conf`：`client_max_body_size 100M`、`fastcgi_read_timeout 600`。
- 上傳端點都沒有 throttle。任何人都可以自行註冊成教練，並立即呼叫證照上傳端點，因為這個端點不要求通過審核。

**攻擊情境／PoC**
製作一張只有幾百 KB、但像素是 30000×30000 的 PNG（壓縮率極高的單色圖）：
```
POST /api/provider/verification/certifications  (multipart image=bomb.png)
```
GD 以 truecolor 解碼需要約 3.6 GB，因此在 512 MB 時觸發 fatal error。單次請求會佔住一個 php-fpm worker，直到記憶體耗盡為止。如果同時送出 `pm.max_children` 個這樣的請求，所有 worker 同時吃到 512 MB，在記憶體有限的 VPS 上可能觸發 OOM，或讓正常請求排隊。

**影響**：可用性受損（API 暫時無法服務）。實際影響取決於 VPS 的記憶體與 `pm.max_children`，所以列為「疑似」。

**建議修改**
- 三個上傳點都加上 `dimensions:max_width=8000,max_height=8000` 驗證規則。這個規則用 `getimagesize` 只讀取檔頭，成本很低。建議抽成同一個常數或 rule 物件，避免三處設定不一致。
- 上傳路由加上 `throttle`（例如每分鐘 10 次）。
- `client_max_body_size` 降到 12M，與應用層的上限一致。可以考慮把 `memory_limit` 降到 256M。

**驗收與測試**（`CourseImageTest`、`ProviderVerificationTest`、`BookingChatAuthTest`）
- 用 `UploadedFile::fake()->image('a.png', 9000, 10)` 上傳：回 422，而且 storage 裡沒有新增檔案。
- 用 2000×2000 的圖上傳：回 201（迴歸測試）。
- 超過 throttle 門檻：回 429。

**影響的 spec**：`course-image-upload`、`provider-verification`、`booking-chat`。

- [ ] 加上 `dimensions` 規則
- [ ] 上傳路由加 throttle
- [ ] 調整 nginx 與 PHP 的上限
- [ ] 確認 VPS 的 `pm.max_children` 與記憶體（第 6 節）

---

## S8　密碼與 token 生命週期（低）

**現況（證據）**
- 密碼最短 6 碼，沒有複雜度要求：`AuthController.php:109`、`:270`、`:492`、`:530`、`:820`、`:1034`。檔案已經 `use Illuminate\Validation\Rules\Password`，但沒有使用。
- 修改密碼後不撤銷其他 token（`:511-513` 等處）。帳號被盜時，即使改了密碼，攻擊者仍然可以繼續使用（7 天加上無限次 refresh）。
- 修改 email 不需要目前密碼，也沒有重新驗證：`:457-459`、`:740-742`、`:987-989`。註冊與修改 email 時也沒有做正規化（`:287`、`:458`）。
- admin 登入沒有帳號鎖定，也沒有 email 正規化：`:852-879`。只靠 `throttle:3,1` 的 IP 限制，可靠程度依賴 F1。
- 所有 token 都是 `*` ability（`createToken('auth_token')`）。角色由 middleware 判斷，影響有限，屬於強化建議。

**攻擊情境**：使用者發現帳號被盜後修改密碼，但攻擊者手上的 token 仍然有效，而且還能持續 refresh。

**建議修改**
- 改用 `Password::min(8)->letters()->numbers()`。如果要加 `uncompromised()`，因為會呼叫外部 API，需要另外評估。
- 修改密碼後執行 `$user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete()`。
- 修改 email 時要求提供 `current_password`。
- admin 登入套用與 S4 相同的鎖定機制。
- 這些修改適合併進 M1（重構 `AuthController` 並抽出 Service）。

**驗收與測試**：修改密碼之後，同一使用者的另一個 token 呼叫 `/api/user` 回 401；不帶 `current_password` 修改 email 回 422；admin 連續 5 次失敗後回 423。

**影響的 spec**：`account-lockout`、`admin-auth`、`provider-auth`、`token-refresh`。

- [ ] 密碼政策
- [ ] 改密碼時撤銷其他 token
- [ ] 改 email 需要目前密碼
- [ ] admin 登入鎖定

---

## S9　OAuth 前端 callback 的 login CSRF（低）

> ✅ **已修復（2026-12-21）**：OpenSpec change `harden-oauth-account-linking`（PR #100／#101）改為 callback 只發出綁定 nonce 的一次性代碼，前端以 `POST /api/auth/google/exchange` 換 token，不再接受 `#token=`；以 `tests/Feature/GoogleTokenExchangeTest.php` 驗證。

**現況（證據）** `frontend/src/views/AuthCallbackView.vue:12-21` 直接把 URL fragment 裡的 token 存進 sessionStorage，沒有任何與這次登入流程的綁定。
```js
const token = new URLSearchParams(window.location.hash.substring(1)).get('token')
sessionStorage.setItem('token', token)
```

**PoC**：攻擊者把 `https://<前端網域>/auth/callback#token=<攻擊者自己的 token>` 傳給受害者。受害者點開後，就以攻擊者的帳號登入。如果受害者沒注意，接著預約或填寫個資，這些資料會寫進攻擊者的帳號。

**影響**：低。需要社交工程，而且受害者看得到登入的是誰。

**建議修改**：callback 改成一次性的 code 交換。後端把 `code → token` 存進 Redis（TTL 60 秒），前端用 `POST /api/auth/google/exchange` 換取 token。發起登入時也在前端 sessionStorage 存一個 nonce，callback 時比對。

**驗收與測試**：code 只能使用一次，第二次回 401；過期的 code 回 401。前端加上手動驗收步驟。

**影響的 spec**：`oauth-state-validation`、`member-portal-ui`。

- [ ] 改成 code 交換（併入 `harden-oauth-account-linking`）

---

## S10　Google token 明文存放與不必要的 offline 權限（低）

> ✅ **已修復（2026-12-21）**：OpenSpec change `harden-oauth-account-linking`（PR #100／#101）不再申請 offline 權限、不保存 Google token，並以 data migration 清空既有 token（正式環境確認殘留 0 筆）；以 `tests/Feature/ClearGoogleTokensMigrationTest.php` 驗證。

**現況（證據）**
- `SocialAuthController.php:26` 申請了 `'access_type' => 'offline', 'prompt' => 'consent'`。
- `:109-116` 把 `access_token` 與 `refresh_token` 寫進 DB。`app/Models/SocialAccount.php` 只把它們設為 `$hidden`，沒有 `encrypted` cast。
- 整個 codebase 找不到任何使用這兩個 token 的程式（`grep refresh_token app/` 只出現在寫入的地方）。

**影響**：DB 或備份外洩時，攻擊者可以長期存取使用者的 Google 基本資料（openid、profile、email scope）。影響有限，但這些資料本來就不需要保存。

**建議修改**：移除 `access_type=offline` 與 `prompt=consent`，不再保存 token（寫入 null）。用 migration 清空既有資料；如果將來需要，改用 `'encrypted'` cast。

**驗收**：callback 之後 `social_accounts.access_token` 與 `refresh_token` 都是 null。

**影響的 spec**：OAuth 相關規格。

- [ ] 移除 offline 權限與 token 保存
- [ ] 用 migration 清空既有 token

---

## S11　文字欄位沒有長度上限（低）

**現況（證據）**
- `ReviewController.php:103`、`:160`：`'comment' => 'required|string|min:1'`
- `ProviderOfferController.php:55`、`:90`：`'description' => 'nullable|string'`
- `AuthController.php:533`、`:714`、`:720-723`：`description`、`certifications`、`dive_sites`、`services`、`facilities` 都沒有上限
- `ScheduleController.php:34`、`:64`：`max_participants` 沒有上限

**影響**：超過 DB 欄位長度時，MySQL strict mode 會造成 500。評價或課程描述被塞入超長內容，會拖慢公開 API 與快取。沒有注入風險，因為前端都以 `{{ }}` 輸出。

**建議修改**：評價 `max:2000`、描述 `max:5000`、教練資料各欄 `max:2000`、`max_participants` `max:100`。實際上限請依 migration 的欄位型別決定。

**驗收與測試**：超過上限回 422，並帶 `errors.<field>`。

**影響的 spec**：`review-lifecycle`、`coach-offers-api`、`provider-auth`、`course-scheduling`。

- [ ] 補上長度與範圍上限，並加上測試

---

## S12　php-fpm 加入外部網路、Redis 沒有密碼（低，疑似）

**現況（證據）**
- `docker-compose.yml:26`：`app`（php-fpm 9000，FastCGI 不需要驗證）同時加入了外部的 `proxy_net`，但只有 nginx 需要透過 `cfdive-network` 連到它。
- `redis` 沒有設定 `requirepass`。`.env.example:48` 雖然有 `REDIS_PASSWORD`，但 compose 沒有把它傳給 Redis。
- 對外的 port 都只綁定 `127.0.0.1`，這部分是正確的。

**攻擊情境**：如果 `proxy_net` 上的其他容器（例如 NPM、Gitea 或其他服務）被入侵，攻擊者可以直接對 `cfdive-app:9000` 送 FastCGI 請求，並帶上 `PHP_VALUE auto_prepend_file=...`，達成遠端執行程式碼。

**建議修改**：除非 NPM 需要直連 `app`（從 nginx 設定看起來不需要），否則把 `app` 從 `proxy_net` 移除；`reverb` 與 `frontend` 才需要留在 `proxy_net`。Redis 加上 `command: redis-server --requirepass ${REDIS_PASSWORD}`。

**驗收**：`docker network inspect proxy_net` 不再列出 `cfdive-app`。從其他容器執行 `redis-cli -h cfdive-redis ping` 回 `NOAUTH`。

- [ ] 調整 compose 的網路
- [ ] 設定 Redis 密碼

---

## S13　缺少安全標頭（低，疑似）

**現況（證據）** `docker/nginx/conf.d/app.conf` 與 `frontend/nginx.conf` 都沒有 `add_header`。NPM 是否另外加上標頭無法從 repo 確認。

**影響**：前端把 token 存在 sessionStorage，admin 端存在 localStorage（M4）。一旦出現任何 XSS，沒有 CSP 可以擋下 token 被讀走。另外也可能遭到 clickjacking。

**建議修改**：在 `frontend/nginx.conf` 加上
- `Content-Security-Policy`：`default-src 'self'; connect-src 'self' https://api.<domain> wss://<reverb>; img-src 'self' https://api.<domain> data:; frame-ancestors 'none'`
- `X-Content-Type-Options: nosniff`
- `Referrer-Policy: strict-origin-when-cross-origin`

API 的 nginx 加上 `X-Content-Type-Options` 與 `X-Frame-Options: DENY`。HSTS 交給 NPM 處理。

**驗收**：`curl -sI` 確認回應中有這些標頭（第 6 節）。

- [ ] 前端加上 CSP 與其他標頭
- [ ] API 加上基本標頭

---

## S14　前端相依套件的 advisory（低）

**現況（證據）** `npm --prefix frontend audit --omit=dev` 回報 high 11、critical 0。
- direct：`axios` 1.16.0（範圍 1.0.0–1.19.0；多數是 Node adapter、prototype pollution gadget、proxy 相關）、`vue` 3.5.34（實際受影響的是 `@vue/server-renderer` 的 SSR XSS，本專案沒有使用 SSR）、`postcss`。
- transitive：`follow-redirects`、`form-data`、`nanoid`、`socket.io-parser`、`engine.io-client`、`ws`、`source-map-js`。

**影響**：這是瀏覽器端的 SPA，大部分 advisory 走不到實際攻擊路徑。axios 的 prototype pollution gadget 需要先有原型污染才能利用。屬於低風險，但升版成本也低。

**建議修改**：執行 `npm --prefix frontend audit fix`，將 axios 升到 ≥ 1.19.1、vue 升到 ≥ 3.5.42。升版後執行 `npm run build`，並手動測試登入、refresh 與聊天。

- [ ] 升版後重跑 audit，確認結果為 0

`composer audit`：**沒有安全 advisory**；有 1 個已棄用的套件 `doctrine/annotations`（沒有替代品，由 l5-swagger 間接引入，僅供參考）。

---

## S15　資訊揭露類（資訊）

| 項目 | 證據 | 建議 |
|------|------|------|
| Swagger UI 公開 | `config/l5-swagger.php:68-71` 的 middleware 是空陣列，`/api/documentation` 列出所有 admin 端點 | 正式環境加上 `auth.basic` 或 IP 白名單，或停用 UI 只保留 JSON。端點本來就能從前端 bundle 反推，所以屬於資訊等級 |
| `/health` 回傳各元件狀態 | `routes/web.php`：`checks: {db, redis, cache}`，沒有驗證 | 對外只回 `ok` 或 `degraded`；詳細內容只讓內網或 NPM 存取 |
| log 中含有 email | `AuthController.php:171` 的 `Log::warning("auth_lockout: ... {$role}:{$email}")`；Sentry 的 breadcrumbs 會收錄 log | 改記 email 的 hash 或 user id。`config/sentry.php:51` 的 `send_default_pii=false` 是正確設定 |
| provider 可以看到學員 email | `ProviderBookingController.php:157` | 屬於業務需求（聯絡學員），確認符合隱私政策即可 |

- [ ] Swagger UI 存取控制
- [ ] 簡化 `/health` 的回應內容
- [ ] log 中的 email 去識別化

---

## S16　基礎設施強化（資訊）

| 項目 | 證據 | 建議 |
|------|------|------|
| 容器以 root 執行 | `docker-compose.yml` 的 `queue-worker`、`scheduler`、`reverb` 沒有設定 `user:`；`Dockerfile` 沒有 `USER` | 這三個服務加上 `user: www-data`；php-fpm 的 worker 本來就以 www-data 執行 |
| build 來源沒有鎖版本 | `Dockerfile` 使用 `COPY --from=composer:latest`；`frontend/Dockerfile` 使用 `npm install` | 改成 `composer:2.11` 搭配 digest；改成 `npm ci` |
| `storage/` 內容會進入 image | `.dockerignore` 沒有排除 `storage/logs`、`storage/framework/sessions` | 加入 `storage/logs/*`、`storage/framework/*/*`，避免本機 log 或 session 被打包 |
| Reverb 設定 | `config/reverb.php`：`allowed_origins => ['*']`、`rate_limiting.enabled=false` | 改成前端網域，並開啟 rate limit。私有頻道本來就需要 bearer token 授權，所以風險低 |
| 部署不等測試結果 | `deploy.yml` 與 `test.yml` 都由 push master 觸發，彼此獨立 | 部署前先跑測試，或改成 `needs` |
| `SESSION_SECURE_COOKIE` 未設定 | `config/session.php:173` 讀取 env，`.env.example` 沒有這個項目 | `.env.example` 補上 `SESSION_SECURE_COOKIE=true`。session 目前只用於 OAuth state |
| `User::$fillable` 含有 `role`、`is_active`；`ProviderProfile` 含有 `verification_status`、`is_active`、`rating`；`Review` 含有 `helpful_count` | 對應的 model 檔案 | 目前所有 `create`／`update` 都用逐欄位指定或驗證過的資料，**沒有實際攻擊路徑**。建議移出 `$fillable`，改成明確 `forceFill` 或在 Service 中指定，避免日後誤用 |

- [ ] 依上表逐項處理（可以分批）

---

## 4. 建議修改順序

1. **S3**：最小、最快，只是刪除一個欄位或路由，可以立即降低 admin token 外洩時的影響範圍。
2. **S1**：管理員停權失效，修法明確（middleware、撤銷 token、OAuth 檢查、可見性）。完成後 S8 的「改密碼撤銷 token」也能沿用同一個 Service。
3. **S2 + S9 + S10**：合併成 `harden-oauth-account-linking`，因為都在 `SocialAuthController` 與 `AuthCallbackView` 裡。S2 已決定採用方案 A（2026-12-21）。
4. **S6**：已在 2026-12-21 確認並關閉 OpenID 註冊，降為低。runner 分離可以排到設定類項目一起做，但新增協作者前必須先完成。
5. **S4 + S8**：合併成 `harden-account-lockout`。依賴 F1 先把 `trustProxies` 收斂到 NPM 的 IP（否則用 IP 區分鎖定沒有意義），建議和 F1 一起排程。
6. **S5**：需要先修改規格、統一兩份規格，並有商業判斷（admin 是否保留例外）。建議與 M2／M8 的 `BookingService` 一起處理。
7. **S7 + S11**：都是驗證規則調整，可以合併成一個小 change（`tighten-input-limits`）。
8. **S12、S13、S14、S15、S16**：設定與升版，不需要走 OpenSpec，可以排進一個 `chore/` 或 `security/` 分支逐項處理。

---

## 5. 已知、未重複

- M4（admin token 存在 localStorage）、M5（正式環境 CORS 允許 localhost）、M6（CI 用 SQLite）、M8（預約狀態在鎖之前讀取）、F1（公開端點沒有 rate limit、`trustProxies('*')`、Redis `maxmemory`）、公開搜尋不跳脫 LIKE：**已知、未重複**。
  - 補充：F1 的嚴重度建議**調高**。除了公開端點以外，`trustProxies('*')` 也讓 member、provider、admin 的登入 throttle 與 S4 的帳號鎖定改善方案失去效果，等於 admin 登入沒有可靠的暴力破解防護。S4、S8 的修法都依賴 F1 先完成。

---

## 6. 審查限制與正式環境驗證指令

以下指令請在 VPS 上執行（只讀取設定，不會輸出密鑰值）：

```bash
# S1 確認（可選）：停用中的帳號是否仍有有效 token
docker compose exec -T app php artisan tinker --execute="echo \App\Models\User::where('is_active',false)->whereHas('tokens')->count();"

# S6：runner 的掛載與標籤
docker inspect gitea-act-runner --format '{{json .Mounts}}' | jq '.[].Source'
docker exec gitea-act-runner sh -c 'ls -l /var/run/docker.sock; test -d /root/myproject && echo has-project-dir'
# Gitea：後台「網站管理 → 使用者帳號」確認帳號清單；repo 設定確認 fork PR 的 Actions 是否需要核准

# S7：php-fpm worker 數量與主機記憶體
docker compose exec -T app sh -c "grep -E '^pm(\.max_children)?\s*=' /usr/local/etc/php-fpm.d/www.conf"
free -m

# S12：proxy_net 上的容器與 Redis 驗證
docker network inspect proxy_net --format '{{range .Containers}}{{.Name}} {{end}}'
docker compose exec -T redis redis-cli CONFIG GET requirepass | tail -1 | sed 's/./*/g'

# S13：實際回應的標頭（在 VPS 內打 localhost，不經外部）
curl -sI http://127.0.0.1:5173/ | grep -iE 'content-security|x-frame|x-content-type|strict-transport|referrer'
curl -sI http://127.0.0.1:8080/api/diving-offers | grep -iE 'x-frame|x-content-type'

# H2／S15：正式環境的 debug、session 與 swagger 設定（只輸出 key 與布林值）
docker compose exec -T app php artisan tinker --execute="var_dump(config('app.debug'), config('session.secure'), config('l5-swagger.defaults.routes.middleware'));"
```

其他限制：
- 沒有執行 `php artisan test`，S1 到 S5 的 PoC 都是根據程式碼推導，沒有實際重現。修正前，建議先寫出會失敗的 Feature 測試來重現問題。
- `phpunit.xml` 使用 SQLite，與並發有關的結論（M8）在測試中無法驗證。
- 沒有審查 NPM（Nginx Proxy Manager）的設定，因此 HSTS、IP 轉送與標頭覆寫的實際行為未知。

---

## 7. 抽查結果：已確認無問題或已生效

| 範圍 | 結論 |
|------|------|
| H1 角色 middleware | ✅ 已生效。`routes/api.php` 的 member、provider、admin 群組分別掛了 `member`、`provider`、`admin` middleware；`/reviews/{id}/helpful` 在 Controller 內檢查 `isMember()`（`ReviewController.php:201`） |
| IDOR（擁有權檢查） | ✅ 以下各處都比對了擁有者：預約 `show`／`destroy`（`member_id`）、教練預約操作（`schedule->provider_id`）、課程與圖片（`provider_id`）、時段、證照（`user_id`）、評價 `update`／`destroy`、通知（`$request->user()->notifications()->findOrFail`）。沒有發現可以讀取或修改他人資源的路徑 |
| 共用路由與 admin | ✅ admin 呼叫即時訊息相關路由時，`authorizeParticipant` 回 false 並得到 403；`unreadCounts` 回空結果；通知只會讀到 admin 自己的通知。行為安全，但規格尚未定案（H1 的未決項目），建議在 S1 的 change 中一併寫進規格 |
| Reverb 頻道 | ✅ `App.Models.User.{id}` 比對 id；`booking.{booking}` 限定 confirmed 預約的參與雙方（`app/Broadcasting/BookingPresenceChannel.php`）。事件只推送到這兩種頻道。client event（whisper）只有已加入頻道的成員能送出，只影響上線狀態的顯示 |
| PR #88 公開列表驗證 | ✅ 已生效（`DivingOfferController.php:16-41`：`q`、`region`、`tag` 有 `max:100`，分頁經過 `PageQuery` 正規化，快取 key 只包含正規化後的參數） |
| 帳號鎖定、OAuth state | ✅ 機制有生效（`hash_equals` 比對、`session()->pull` 只能使用一次）；設計上的問題見 S4 與 S2 |
| Mass assignment | ✅ 沒有任何 `create()`／`update()` 直接使用 `$request->all()`；`$request->all()` 只出現在 `Validator::make`。`role` 在註冊時寫死。`$fillable` 的強化建議見 S16 |
| 注入 | ✅ 只有 4 處 `selectRaw`，都是固定字串，沒有混入使用者輸入；排序經由 `match` 白名單；LIKE 查詢使用參數綁定；沒有 shell 呼叫。`DB::statement` 只出現在 migration，內容是固定的 DDL |
| 檔案上傳的路徑與類型 | ✅ 檔名一律是 `Str::uuid().jpg`，目錄由伺服器端的 id 組成，沒有路徑穿越的可能。上傳後一律重新編碼成 JPEG，所以無法上傳 HTML、SVG 或 PHP。證照刪除時，model 的 `deleting` 事件會一併刪除檔案（`ProviderCertification.php:17-19`）。剩下的問題只有 S7（像素限制）；另外，證照存在公開 disk、以不可猜測的 UUID URL 存取，這點記錄為已知取捨 |
| 前端 XSS | ✅ `frontend/src` 沒有 `v-html`、`innerHTML`、`insertAdjacentHTML`。聊天內容、評價與課程描述都以 `{{ }}` 輸出。`:src`／`:href` 綁定的都是伺服器產生的 storage URL。沒有 `console.log` 輸出 token。Email 通知使用 MailMessage 的 `line()`，經由預設模板跳脫 |
| Sentry | ✅ `send_default_pii=false`；SQL bindings 的 breadcrumbs 預設關閉 |
| 對外 port | ✅ nginx、frontend、db、reverb 都只綁定 `127.0.0.1` |
| CI secrets 與指令注入 | ✅ workflow 沒有引用 `secrets.*`，也沒有把 `${{ github.event.* }}` 拼進 `run`。剩下的風險見 S6 |
| `.dockerignore` | ✅ 已排除 `.env`、`.env.production`、`.git/`，所以密鑰不會被打包進 image |
| 教練審核狀態 | ✅ 送審需要狀態機允許的轉換，而且至少要有 1 張證照；審核中或已通過時不能修改證照；只有 admin 能 approve 或 reject。沒有發現繞過的路徑 |
