# Design

## Context

目前的 Google 登入流程（`SocialAuthController`）：

1. `redirectToGoogle` 產生 state，存進 session，同時申請 `access_type=offline`、`prompt=consent`。
2. `handleGoogleCallback` 驗證 state 後，依序比對：
   - 既有的 social account（以 Google id 比對）
   - 同 email 的使用者：直接綁定，這就是 S2 的問題
   - 都沒有時，建立新會員
3. 建立新會員時，三張表分開寫入，沒有包在 transaction 裡。`MemberProfile` 建立失敗時例外會被吞掉，留下沒有 profile 的會員（`docs/analysis/2026-12-21-phpstan-null-safety-todo.md` 的 C 類風險）。
4. 成功後建立 `google-auth` token，以 `#token=` 導回前端。前端 `AuthCallbackView.vue` 直接把這個值存入 sessionStorage（S9 的問題）。

**限制**
- 前端與 API 不同網域，前端的 XHR 不帶 API 網域的 session cookie。session 只在 redirect 與 callback 這兩次瀏覽器導航時有效。
- 測試用 SQLite，email 比對區分大小寫；正式環境的 MySQL collation 不區分大小寫。
- 部署順序是新程式碼先上線、後跑 migration，見 CLAUDE.md「Migration 與自動部署」。
- `trustProxies('*')`（F1，尚未處理）會讓以 IP 為單位的 throttle 可被繞過。

## Goals / Non-Goals

**Goals：**
- 只有能證明擁有某個 Google 身分的人，才能經由 Google 登入取得該身分綁定的帳號；不再有機會把 Google 身分接到別人建立的帳號上。
- Sanctum token 不再出現在任何 URL 中；前端只接受自己發起的那次登入流程的結果。
- 不保存任何 Google token。

**Non-Goals：**
- 不改 `oauth-state-validation` 的 state 規則。
- 不處理 `is_active`（屬於 S1）。
- 不新增已登入狀態下的主動綁定端點。
- 不刪除 `social_accounts` 的 token 欄位：只清空資料，欄位依兩階段原則之後再刪。

## Decisions

### D1：同 email 的既有帳號一律不綁定（方案 A），且不分角色

callback 的判斷順序：

0. 先驗證 state（既有規則），再 `session()->pull('oauth_nonce')`；沒有 nonce → `oauth_failed`。這兩項都在呼叫 Socialite 與任何 DB 寫入之前（見 D6）
1. `email_verified` 不是 `true` → `oauth_email_unverified`
2. Google 回傳的 email 為空（null 或空字串）→ `oauth_failed`。`NormalizesEmail` 只接受 `string`，null 會丟 `TypeError`，不是 `\Exception`，原本的 catch 接不到，會變成 500
3. 以 Google id 找到既有綁定 → 沿用（非會員維持 403 JSON）
4. 正規化後的 email 已存在 → `oauth_email_exists`
5. 以上皆否 → 建立新會員

- **為什麼不分角色**：原本 provider／admin 在步驟 3 會回 JSON 403，會員則被自動綁定。改成統一導向 `oauth_email_exists`，瀏覽器不會再看到裸 JSON，邏輯也只剩一條分支。
- **列舉帳號的疑慮**：`oauth_email_exists` 確實透露了「此 email 已註冊」，但只有通過 Google 驗證、擁有該 email 的人看得到，等於只告訴本人自己的 email 已註冊，不構成列舉。
- **考慮過的替代方案**：方案 B（自動綁定，同時撤銷 token 並重設密碼）。已於 2026-12-21 決定不採用，原因是會讓合法使用者的密碼無預警失效。

### D2：`email_verified` 嚴格比對布林 `true`，並且最先檢查

- 讀取 `$googleUser->getRaw()['email_verified']`，以 `=== true` 判斷。Google userinfo v3 回傳的是 JSON 布林。缺少欄位或型別不符一律視為未驗證：寧可誤擋，也不放行。
- **為什麼放在查詢既有綁定之前**：一律先檢查，流程最單純，也避免未驗證的 Google 身分沿用舊綁定。正常的 Google 帳號都是已驗證，影響可以忽略。

### D3：email 以既有的 `NormalizesEmail` trait 正規化

- callback 改用 `App\Traits\NormalizesEmail`（trim + 小寫），比對與儲存都使用正規化後的值。
- **既有資料**：`registerMember` 目前沒有正規化就儲存，所以舊帳號可能有大寫 email。
  - 正式環境的 MySQL collation 不分大小寫，查得到。
  - SQLite 會區分大小寫。測試的既有帳號一律以小寫建立，大小寫情境以「Google 端傳來大寫」的方向測試。
  - 這一點不能只靠 SQLite 測試證明，要在回報中註明。

### D4：新會員的三筆寫入包在 `DB::transaction()`

- `User::create`、`MemberProfile::create`、`SocialAccount::create` 放在同一個 transaction，並移除吞掉例外的內層 try／catch。
- 失敗時由外層 catch 導向 `oauth_failed`，log 只記例外類別，不記 email 或 message（message 可能含有 SQL 與 email）。
- 不需要 `lockForUpdate`。兩個請求同時用同一個 Google id 建立帳號時，`social_accounts` 的 unique(`provider`,`provider_id`) 與 `users.email` 的 unique 會讓後到的請求失敗並回滾，使用者重試即可登入。

### D5：一次性代碼存在 cache，token 延後到 exchange 才建立

callback 成功時：

1. 產生代碼：`bin2hex(random_bytes(32))`。
2. cache key 為 `oauth_code:` 加上 `hash('sha256', 代碼)`，value 為 `{ user_id, nonce }`，TTL 60 秒。
   - key 只放雜湊值，Redis 外洩時拿不到可用的代碼。
3. 導向 `#code=<代碼>`。

exchange 時：

1. 先 `Cache::pull` 取出並刪除。**不論 nonce 是否相符，代碼都會失效**，防止以同一個代碼嘗試多個 nonce。
2. 以 `hash_equals` 比對 nonce。
3. 重新查詢使用者，確認存在且角色仍為 `member`。
   - cache 值不是預期結構（不是陣列、缺 `user_id` 或 `nonce`、`nonce` 不是字串）時一律 401，不讓 `hash_equals` 收到非字串而丟 `TypeError`。
   - `Cache::pull` 丟例外（Redis 故障）時不另外處理，回 500，屬於 fail-closed；session 同樣依賴 Redis，故障時整條 OAuth 流程本來就會失敗。
   - callback 端的 `Cache::put` 位於既有的外層 try／catch 內，失敗時導向 `oauth_failed`；此時新會員可能已建立，使用者重試即走「沿用既有綁定」，不會有一致性問題。
4. 建立 `google-auth` token，名稱與現行相同。

**為什麼延後建立 token**：沒被換走的代碼過期後，不會在 DB 留下孤兒 token。

**考慮過的替代方案**：
- 把 token 放進 cache、由 exchange 取出：DB 仍會產生可能沒人使用的 token，而且 Redis 裡會存放可直接使用的憑證。
- 寫進新的資料表：需要 schema migration，且必須另外處理清理。cache 的 TTL 已經足夠。

### D6：nonce 由前端產生、經過 session 交給 callback

- 前端以 `crypto.getRandomValues` 產生 32 bytes，轉成 hex，存入 sessionStorage `oauth_nonce`，再導航到 `/api/auth/google/redirect?nonce=...`。
- 後端以 regex `^[0-9a-f]{64}$` 驗證格式，存入 `session('oauth_nonce')`。callback 在 state 驗證通過後、呼叫 Socialite 之前就用 `session()->pull` 取出；沒有 nonce 時直接導向 `oauth_failed`，不會建立任何使用者或綁定。取出的 nonce 放進代碼的 cache value。
- exchange 時前端從 sessionStorage 取出並立即刪除 nonce，與 code 一起送出。
- **能防 login CSRF 的原因**：攻擊者自己登入取得的代碼，綁定的是攻擊者瀏覽器的 nonce。受害者的瀏覽器沒有這個 nonce（或有另一個），exchange 必定失敗。
- **為什麼不用 cookie**：前端與 API 不同網域，要讓 XHR 帶 API 網域的 cookie，得調整 CORS credentials 與 SameSite 設定，改動範圍比較大。

### D7：exchange 路由的位置與 middleware

- 新增於 `routes/api.php`，與 Google redirect／callback 放在一起，但不在 `StartSession` 群組內（不需要 session）。
- 掛 `throttle:10,1,oauth-exchange`，沒有角色 middleware，也不需要 `auth:sanctum`，因為代碼本身就是憑證。
  - **為什麼要加第三個參數（prefix）**：數字型 throttle 的 key 只有「domain + IP」，不含路由（`ThrottleRequests.php:101,228`）。不加 prefix 時，exchange 會與 `/member/login`、`/provider/login` 共用同一個每分鐘 10 次的桶，同一 NAT 後的一般登入會擠掉 Google 登入。加上 prefix 即可分開計數，不必新增命名 limiter。
- 驗證放在新的 FormRequest `app/Http/Requests/GoogleTokenExchangeRequest.php`（`code`、`nonce` 皆為 required string，max 128）。
- 這是專案第一個 FormRequest（`app/Http/Requests/` 目前不存在）。
- `bootstrap/app.php` 沒有全域轉換 `ValidationException`，Laravel 預設的 422 回應只有 `{ message, errors }`，沒有 `status`。因此 FormRequest 必須覆寫 `failedValidation`，丟出 `HttpResponseException`，內容為 `{ status: false, message, errors }`。
- 不改全域 handler，避免影響其他端點既有的 422 格式。

### D8：S10 移除離線權限、停止保存 token、以 data migration 清空

- `redirectToGoogle` 的 `with()` 只保留 `state`。
- `SocialAccount::$fillable` 移除 `access_token`、`refresh_token`、`expires_in`，callback 也不再傳入這三個欄位。即使有人誤傳，也不會被寫入。
- 新增 migration `xxxx_clear_google_tokens_from_social_accounts`：
  - 以 Query Builder 執行，條件是「三欄中任一非 null」：`DB::table('social_accounts')->where(fn ($q) => $q->whereNotNull('access_token')->orWhereNotNull('refresh_token')->orWhereNotNull('expires_in'))->update([三欄 => null])`。
  - 可以重跑；`down()` 為空，因為清掉的資料無法還原。
  - 這個 migration 只做這一件事。
- **與新舊程式碼的相容性**：
  - 舊程式碼在 migration 前後都能運作，欄位仍在，而且是 nullable。
  - 新程式碼不讀寫這三個欄位。
  - 因此不需要分開部署。

## 安全確認

- **輸入驗證**
  - redirect 的 `nonce`：在 controller 以 regex `^[0-9a-f]{64}$` 驗證（GET 導向端點，失敗要導回前端而不是回 422，因此不用 FormRequest）。
  - exchange 的 `code`、`nonce`：在 `GoogleTokenExchangeRequest` 驗證為 `required|string|max:128`。
  - Google 回傳的資料：`email_verified` 嚴格比對 `true`（D2），email 為空時直接失敗（D1 步驟 2），再經 `NormalizesEmail` 正規化。
  - 沒有任何輸入拼接進 SQL 或 shell；code 只以 sha256 雜湊後當 cache key。
- **資料庫**
  - 全部使用 Eloquent／Query Builder；migration 用 `DB::table`，沒有 raw SQL。
  - 新會員的三張表寫入包在 `DB::transaction()`（D4）。
  - 沒有列表查詢，callback 與 exchange 都是單筆查詢，沒有 N+1。
- **權限**
  - exchange 不掛 `auth:sanctum` 與角色 middleware：呼叫者此時尚未登入，憑證是「代碼 + nonce」本身。
  - 未授權的人可以呼叫，但沒有有效代碼與相符 nonce 只會得到 401；代碼 256 bits 隨機、60 秒、一次性，搭配 `throttle:10,1`。
  - exchange 重新確認使用者仍存在且角色為 member 才發 token；發出的 token 永遠屬於代碼對應的會員，與呼叫者帶的 Authorization 無關（跨角色測試見 tasks 3.11）。
  - redirect／callback 維持既有的公開路由與 state 驗證。
- **前端**
  - 錯誤訊息以固定對照表、`{{ }}` 輸出，不用 `v-html`，也不把 `route.query.error` 原文渲染到頁面。
  - exchange 是未登入呼叫，不帶 Authorization header；拿到 token 後沿用現有的 profile 取得流程（帶 Bearer）。
  - token 存 sessionStorage，不再從 URL 讀取。
- **輸出**
  - log 只記例外類別，不記 email、例外 message、code、nonce 或 token。
  - 回應只有 exchange 成功時含 token；所有失敗回應的 message 固定，不帶出原因。
  - `SocialAccount::$hidden` 保留現有的 `access_token`、`refresh_token`，欄位刪除前仍避免序列化外洩（`expires_in` 不是機敏值，原本就不在其中）。

## Risks / Trade-offs

- **[部署瞬間進行中的 OAuth 流程失敗]**：可能的情況有兩種：舊前端呼叫新後端時沒有帶 nonce，或者舊後端導回新前端時帶的是 `#token=`。
  - 緩解：影響只有一次登入失敗，使用者重新點「以 Google 登入」即可。前後端由同一次部署更新，不另做相容層。
- **[既有會員看到 `oauth_email_exists` 後無路可走]**：原本用密碼註冊、從沒用過 Google 登入的會員，之後改點 Google 會被擋下。
  - 緩解：提示文字引導改用密碼登入；主動綁定列為後續 change。
  - 另外，**已經綁定的會員不受影響**。
- **[`Cache::pull` 不是原子操作]**：兩個同時送出、帶同一組 code 與 nonce 的請求，理論上可能都拿到 token。
  - 緩解：要同時持有 code 和 nonce 才做得到，也就是同一個瀏覽器的使用者本人，沒有安全上的影響。
- **[只拿到代碼的人可以讓代碼失效]**：D5 先 `Cache::pull` 再比對 nonce，所以任何取得代碼的人（例如瀏覽器擴充套件讀到網址）即使沒有 nonce，也能搶先呼叫 exchange 讓代碼作廢。
  - 影響：只會讓那一次登入失敗，攻擊者拿不到 token；使用者重新登入即可。這是為了防止以同一代碼反覆嘗試 nonce 而接受的取捨。
- **[nonce 會出現在 access log]**：redirect 的 URL 帶 `?nonce=`，nginx／proxy 的 access log 會記下。nonce 單獨沒有用，必須搭配只存在 URL fragment（不會送到伺服器）的代碼，風險很低。
- **[多分頁同時登入]**：server session 跨分頁共用，後發起的分頁會覆蓋 `oauth_state`／`oauth_nonce`，先發起的分頁在 callback 會因 state 不符導向 `oauth_failed`，重試即可（fail-closed）。callback 頁重新整理時 hash 已被清除，同樣導向 `oauth_failed`。
- **[throttle 可被偽造 `X-Forwarded-For` 繞過]**（F1）：throttle 在這裡只是縱深防禦。代碼有 256 bits 隨機值，而且綁定 nonce，猜不到。F1 會另外處理。
- **[SQLite 無法驗證 MySQL 的大小寫比對]**：見 D3，在回報中註明。
- **[過去已被自動綁定的帳號]**：這次修正只防止新的綁定，無法發現或解除過去可能已遭利用的綁定。
  - 緩解：Migration Plan 附上唯讀的稽核查詢，由使用者自行判斷是否需要處理。

## Migration Plan

1. 規劃 PR（本次 change 的文件）合併後，才開始實作。
2. 實作 PR 包含 data migration。依 CLAUDE.md 屬於**破壞性 migration**（會更新既有資料）。
   - 提 PR 前執行 `bash docker/check-migrations.sh 1 --seed`。
   - **merge 前由使用者在 VPS 執行 `mysqldump` 備份**。
3. 唯讀預檢與稽核，在 VPS 上執行，只輸出筆數：
   ```sql
   -- 即將被清空的 token 列數（僅供參考，不影響是否可 merge）
   SELECT COUNT(*) FROM social_accounts
   WHERE access_token IS NOT NULL OR refresh_token IS NOT NULL OR expires_in IS NOT NULL;

   -- 稽核：先以密碼註冊、之後才被 Google 自動綁定的帳號數
   -- （綁定時間比帳號建立時間晚 1 分鐘以上，可能是 S2 的情境）
   SELECT COUNT(*) FROM social_accounts sa
   JOIN users u ON u.id = sa.user_id
   WHERE sa.provider = 'google'
     AND sa.created_at > u.created_at + INTERVAL 1 MINUTE;
   ```
   第二個查詢的結果大於 0 時，代表過去曾發生自動綁定，不一定是攻擊。是否逐筆檢視由使用者決定，不阻擋這次部署。
4. **Rollback**：正式環境不會執行 `down()`。程式碼可以 revert 後重新部署，但清掉的 Google token 無法還原。這些 token 本來就沒有任何程式使用，不影響功能。

## Open Questions

- 無。
