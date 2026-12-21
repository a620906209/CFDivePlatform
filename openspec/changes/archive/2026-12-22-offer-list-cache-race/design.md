# Design

## Context

- `DivingOfferController::index` 用 `Cache::tags(['diving_offers'])->remember($cacheKey, 180, fn)` 產生列表。`remember` 是「讀 → miss → 執行 callback 查資料庫 → 寫入」，讀與寫之間沒有任何保護。
- 6 個清除點都呼叫 `Cache::tags(['diving_offers'])->flush()`：
  - `AdminVerificationController::approve`、`reject`：`$profile->update(...)`（autocommit）之後
  - `ProviderOfferController::store`、`update`、`destroy`：`create`／`save`／`delete`（autocommit）之後
  - `AccountStatusService::flushOfferCache()`：toggle transaction commit 之後，包在 try/catch 內只 `report()`
  - 這 6 個呼叫都發生在資料變更 commit 之後，本 change 不需要調整呼叫時機。
- 我查了 vendor 內 Laravel 13 的實作：
  - `TaggedCache::taggedItemKey()` 是 `sha1(namespace).':'.$key`，而且在 `put()` 的當下才計算。
  - `RedisTagSet` 的 tag id 是固定字串，清除只刪掉已登記的項目，之後的寫回仍然有效。
  - array store（測試用）清除時會刪除 tag id，下次寫入時產生新 id；舊請求在清除後才 `put()`，會用新的命名空間寫入，所以一樣讀得到。
  - 結論：在正式環境（Redis）與測試環境（array）上，競態都能重現。
- 正式環境 `CACHE_STORE=redis`，測試 `CACHE_STORE=array`。

## Goals / Non-Goals

**Goals:**

- 在列表請求與失效動作任意交錯時，失效完成之後開始的列表請求都讀到新資料。舊請求可以把舊結果寫進快取，但必須寫在之後不會被讀到的位置。
- 6 個失效點共用同一個實作。
- 以可控制時序的 Feature 測試重現競態，並證明修正前會失敗。

**Non-Goals:**

- 不改變 5 個既有失效點的失敗語意（目前沒有 try/catch，失敗回 500），也不改變 `AccountStatusService` 的 best-effort 語意。
- 不處理其他快取（`offer_review_distribution_{id}`、`admin_stats`）。
- 不讓目前不清除快取的異動（評價重算、封面圖片）改為清除；這些原本就最長 180 秒後反映，維持原狀。
- 不解決「與失效同時進行的請求」看到哪一版：請求在失效完成之前就已開始，回傳舊或新都可以接受。

## Decisions

### 1. 用隨機世代 token 組 key，取代 tag 與 flush

- `OfferListCache::key(array $params): string`
  - 讀取 `Cache::rememberForever('diving_offers:generation', fn () => (string) Str::uuid())`，組成 `diving_offers:{token}:{md5(serialize($params))}`。
  - `$params` 沿用現有正規化後的 `q`、`region`、`tag`、`per_page`、`page`。
- `OfferListCache::invalidate(): void`：`Cache::forever('diving_offers:generation', (string) Str::uuid())`。
- `index` 改成 `Cache::remember($offerListCache->key($params), 180, fn)`，不再使用 tag。
  - 讀 token 的動作在 callback 查資料庫之前完成（`key()` 在呼叫 `remember` 之前求值）。

**為什麼這樣就正確**：把失效動作寫入新 token 的時間點稱為 T。

- 請求在 T 之前讀到舊 token：不論它查到新或舊資料，都寫進舊 token 的 key。T 之後沒有人會再讀這個 key，它最多 180 秒後過期。
- 請求在 T 之後讀到新 token：它的查詢發生在 T 之後，而 T 在資料變更 commit 之後，所以查到的一定是新資料（列表的分頁筆數查詢與取資料查詢都是 autocommit 的 SELECT，看得到已 commit 的資料）。

**為什麼用隨機值，不用遞增計數器**：

- token 項目可能被 Redis 淘汰或被手動清除。計數器重新從 0 開始時，可能撞上 180 秒內仍存在的舊 key，讓舊結果復活。
- 隨機 UUID 不會重複，任何時間點寫入的新值都只會指向空的 key。
- 同理，`rememberForever` 在 token 遺失時，兩個請求可能各自寫入不同的新值，後寫的覆蓋先寫的。這最多讓先寫的那份快取成為孤兒，不會讀到舊資料，所以不需要用 `Cache::add` 或鎖。
- `rememberForever` 的寫入也可能落在 `invalidate()` 之後，把新 token 蓋回成該請求產生的值 X。這仍然安全：`rememberForever` 是先寫入 token 再回傳，請求在拿到 X 之後才查詢，所以它的查詢在 X 寫入之後、也就在 `invalidate()` 與 commit 之後，查到的是新資料；以 X 為前綴的 key 只會存新資料，以被蓋掉的 token 為前綴的 key 則成為孤兒。

**替代方案（不採用）**：

- 失效後延遲再清除一次（double delete）：只能縮小窗口，無法消除，而且需要 queue job。
- 寫入前比對版本（讀 token → 查詢 → 寫入前再讀一次，不同就不寫）：讀與寫之間仍有窗口，需要 Lua 或鎖才能原子化，比改 key 複雜。
- 保留 tag 並另外加 token：tag 不再有用途，兩套機制並存只會增加理解成本。

### 2. 抽成 `App\Services\OfferListCache`

- 只有 `key()` 與 `invalidate()` 兩個 public 方法，token 的快取 key 名稱是 class 常數。
- 透過 DI 注入：`DivingOfferController`、`ProviderOfferController`、`AdminVerificationController` 以建構子注入，`AccountStatusService` 也以建構子注入。
- `AccountStatusService::flushOfferCache()` 保留（S1 的測試以 partial mock 覆寫它），內容改為呼叫 `$this->offerListCache->invalidate()`。

### 3. 失敗語意不變

- `invalidate()` 與舊的 `flush()` 一樣，可能因快取服務異常而拋出例外。
- 5 個既有失效點維持不包 try/catch：失敗時資料已 commit，回 500。這是現狀，改成 best-effort 屬於另一個決策，不在本 change。
- `AccountStatusService` 維持 try/catch + `report()`。token 寫入失敗時，舊 token 的 key 仍在，列表最遲 180 秒後反映，與 S1 的保證一致。

## 安全確認

- **輸入驗證**：沒有新增或修改端點參數。`DivingOfferController::index` 在 Controller 層以 `Validator::make($request->query(), ...)` 驗證（`q`、`region`、`tag` 為 `nullable|string|max:100`，另有 `per_page`、`page`），失敗直接回 422，在讀取 token 與查詢之前。外部輸入只進入 Query Builder 的參數綁定（`where`、`like` 綁定值），以及 `md5(serialize($params))` 產生的 cache key 雜湊；沒有拼接進 raw SQL 或 shell。token 是伺服器端產生的 UUID，不來自外部輸入。
- **資料庫**：列表查詢維持 Eloquent（`DivingOffer::query()->visibleToPublic()` 加 `paginate`），本次不新增查詢或寫入。6 個失效點的資料寫入沿用現有程式碼（`AccountStatusService` 的 toggle 在既有 `DB::transaction()` 內，其餘為單表寫入），本次只把 commit 後的 `flush()` 換成 `invalidate()`，不改變 transaction 範圍；快取操作不是資料庫寫入，不放進 transaction。N+1：列表呼叫 `formatOffer($o, false)`，不讀取 `courseImages` 等關聯，本次不改查詢與格式化，風險不變；既有列表測試已建立多筆資料，`preventLazyLoading` 會攔下新增的延遲載入。
- **SQL／shell 拼接**：沒有 raw SQL，沒有 shell 呼叫。
- **權限**：沒有新增或修改路由，middleware 不變（`GET /api/diving-offers` 公開；provider 與 admin 路由維持 `auth:sanctum` + `active` + 角色）。
- **前端**：不影響。
- **輸出與日誌**：token 是隨機 UUID，不含使用者資料，不寫進回應也不寫進 log。

## Risks / Trade-offs

- **[舊 key 殘留]** 每次失效後，舊 token 的列表項目要等 180 秒 TTL 才過期，不會立即刪除。列表 key 的數量受分頁與篩選組合限制，180 秒內的殘留量與現在被清除前的量相同。
  - → 可接受，不需要處理。
- **[部署切換]** 部署後新程式碼改讀 token key，舊的 tagged 項目不再被讀取，最多 180 秒後過期。Redis 中的 tag 索引 `tag:diving_offers:entries` 可能殘留。
  - → 不影響功能；需要時可在 VPS 執行 `php artisan cache:prune-stale-tags` 清理。沒有 migration，也沒有 queued 類別異動。
  - 容器替換期間新舊程式碼可能短暫並存（spec 把這段期間排除在保證範圍之外，不做自動化驗證）：兩邊的 key 空間不相交，不會讀到對方的資料；但舊程式碼的 `flush()` 不會換 token，新程式碼的 `invalidate()` 也不清舊 tag 項目，依兩邊快取項目的 TTL 推論，這段期間的異動預期最多晚 180 秒反映；這是風險評估，不是規格保證。回滾到舊版時，token key 只會成為不再被讀取的孤兒。
- **[Redis 不可用]** 讀取 token 與讀寫列表快取屬於同一個故障域：Redis 不可用時列表回 500，與現行 `Cache::tags()->remember()` 相同，沒有新增失敗路徑。
- **[Redis 淘汰 key]** 目前 compose 的 redis 未設 `maxmemory`，不會淘汰；日後若改為 `allkeys-*` 政策而淘汰 token，下一個請求會建立新 token，效果等同列表快取全部失效，不會讀到舊資料；`volatile-*` 政策不會淘汰沒有 TTL 的 token。
- **[每次列表請求多一次快取讀取]** 讀 token 需要多一次 Redis GET。
  - → 成本很低，可以接受。
- **[測試限制]** 測試使用 array store，不是 Redis。
  - → 正確性靠的是 key 的設計，不依賴 store 的 tag 行為。競態測試在 array store 上能重現舊實作的錯誤（見 Context），足以作為回歸測試。Redis 上的行為列入 tasks 第 5 組人工驗證。
