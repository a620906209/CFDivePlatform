# Tasks

## 1. 分頁參數正規化

- [x] 1.1 [後端] 新增 `app/Http/Pagination/PageQuery.php`：`MAX_PER_PAGE = 50`、`resolvePerPage(mixed $value, int $default): int`（`FILTER_VALIDATE_INT` 失敗回預設值，成功夾在 1–50）、`resolvePage(mixed $value): int`（規則同 `Paginator::resolveCurrentPage()`，失敗或小於 1 回 1）（design D2）
- [x] 1.2 [單元測試] 新增 `tests/Unit/PageQueryTest.php`：`resolvePerPage` 對 `null`、`'abc'`、`'5.5'`、`['5']`、`'-1'`、`'0'`、`'1'`、`'50'`、`'51'`、`'999'` 的結果；`resolvePage` 對 `null`、`'0'`、`'-3'`、`'abc'`、`'2abc'`、`'02'`、`'99999999999999999999'`、`['2']`、`'2'` 的結果（除 `'2'` 外皆回 1，與 `Paginator::resolveCurrentPage()` 一致）

## 2. 課程列表 `DivingOfferController::index`

- [x] 2.1 [後端] `index()` 開頭以 `Validator::make($request->query(), ['q' => 'nullable|string|max:100', 'region' => ..., 'tag' => ...])` 驗證，失敗回 422 `{ status: false, message: '驗證失敗', errors }`，位置在讀寫快取之前（design D3）
- [x] 2.2 [後端] `index()` 以 `PageQuery::resolvePerPage($request->query('per_page'), 12)`、`PageQuery::resolvePage($request->query('page'))` 取得分頁值，`paginate($perPage, ['*'], 'page', $page)` 明確傳入頁碼；查詢條件改讀驗證後的值（design D2、D4）
- [x] 2.3 [後端] `index()` 快取 key 改為 `'diving_offers_'.md5(serialize(['q'=>…, 'region'=>…, 'tag'=>…, 'per_page'=>$perPage, 'page'=>$page]))`（design D4）
- [x] 2.4 [整合測試] 新增 `tests/Feature/DivingOfferListingTest.php`，涵蓋 `diving-offers-api`「課程列表 API」既有 scenario（這些 scenario 目前沒有測試，且 2.2 改了參數讀取方式，需要回歸保護）：無參數預設 12 筆且含 `provider_id`、`q` 搜尋 `title`／`location`、`region` 完全相等、`tag` 部分比對、`page=2&per_page=6`
- [x] 2.5 [整合測試] `DivingOfferListingTest`：`per_page=-1` 與 `0` 回 200、`data` 長度 1、`meta.per_page` 1、`meta.total` 3；`per_page=51` 在 51 門課程時回 50 筆；`per_page=abc`／`5.5`／`per_page[]=5` 在 13 門課程時回 12 筆
- [x] 2.6 [整合測試] `DivingOfferListingTest`：`page=0`／`abc`／`2abc`（`per_page=1`）的 `meta.current_page` 為 1，且 `data` 與 `page=1` 相同
- [x] 2.7 [整合測試] `DivingOfferListingTest`：`q[]`、`region[]`、`tag[]` 各回 422，body `status` 為 false、`message` 為「驗證失敗」、`errors` 含對應鍵；`q` 為 101 個中文字回 422：測試開始時先 `Cache::flush()` 確保快取為空，請求後直接斷言快取未寫入——`Cache::tags(['diving_offers'])->has()` 對「以該 `q` 正規化後的 key」（`q` 101 字、`region`／`tag` null、`per_page` 12、`page` 1，同 2.3）與舊 key `md5(serialize($request->all()))` 皆為 false；另斷言該請求期間 `diving_offers` 查詢次數為 0；`q` 為 100 個中文字回 200 且 `data` 為空陣列
- [x] 2.8 [整合測試] `DivingOfferListingTest`：分別以 member、provider、admin 的 Sanctum token 發送 `GET /api/diving-offers?per_page=-1` 與 `?q[]=x`，結果與未登入相同（200 且 1 筆；422 且 `status` 為 false），確認公開端點不因角色改變行為（CLAUDE.md 授權規範的跨角色測試）

## 3. 課程列表快取 key

- [x] 3.1 [整合測試] 更新 `tests/Feature/DivingOfferCacheTest.php` 的 `listCacheKey()`，改用與 2.3 相同的正規化陣列（`q`／`region`／`tag` 為 null、`per_page` 12、`page` 1）；既有 Provider 新增／修改／刪除清快取的 3 個測試保持通過
- [x] 3.2 [整合測試] `DivingOfferCacheTest`：先打 `/api/diving-offers`，再打 `?x=1`、`?x=2`，以 `countOfferQueriesWhile()` 斷言兩次都是 0 次 `diving_offers` 查詢
- [x] 3.3 [整合測試] `DivingOfferCacheTest`：先打 `?per_page=50`，再打 `?per_page=51`、`?per_page=999`，斷言兩次都是 0 次 `diving_offers` 查詢
- [x] 3.4 [整合測試] `DivingOfferCacheTest`：3 門課程，先打 `?per_page=1&page=2abc`，再打 `?per_page=1&page=2`，斷言後者 `meta.current_page` 為 2、`data[0].id` 是第 2 頁的課程
- [x] 3.6 [整合測試] `DivingOfferCacheTest`：3 門課程，先打 `?per_page=1&page=2abc`，再打 `?per_page=1&page=1`、`page=0`、`page=abc`，以 `countOfferQueriesWhile()` 斷言三次都是 0 次 `diving_offers` 查詢（3.4 只能抓到 key 漏掉 page；本項抓 key 誤用原始頁碼字串的回歸）
- [x] 3.5 [整合測試] 確認 `api-cache-layer` 既有 scenario 的測試仍通過：`test_index_second_identical_request_does_not_query_offers`、`test_index_is_identical_when_served_from_a_serializing_cache`

## 4. 評價列表 `ReviewController::publicList`

- [x] 4.1 [後端] `publicList()` 的 `$perPage` 改用 `PageQuery::resolvePerPage($request->query('per_page'), 20)`；其餘（`sort`、distribution 快取）不變
- [x] 4.2 [整合測試] `tests/Feature/ReviewTest.php`：`per_page=200` 時 `data.meta.per_page` 為 50（既有 scenario「per_page 超出上限時截斷」目前沒有測試）
- [x] 4.3 [整合測試] `ReviewTest`：3 則評價時 `per_page=-1` 與 `0` 回 200、`data.reviews` 長度 1、`data.meta.per_page` 1、`data.meta.total` 3
- [x] 4.4 [整合測試] `ReviewTest`：21 則評價時 `per_page=abc` 與 `per_page[]=5` 回 200、`data.reviews` 長度 20、`data.meta.per_page` 20
- [x] 4.5 [整合測試] `ReviewTest`：「取得評價列表（含 summary，含分頁）」目前沒有斷言分頁 meta。新增測試：未登入請求某課程（3 則評價）`?per_page=2&page=2`，斷言 200、`data.summary` 含 `average`／`total`／`distribution`、`data.meta` 為 `current_page` 2、`last_page` 2、`per_page` 2、`total` 3，`data.reviews[*].reviewer_name` 皆為「匿名潛水者」、不含 `is_mine` 鍵、`has_voted` 皆為 false
- [x] 4.6 [整合測試] `ReviewTest`：「votes 透過 eager loading 查詢」目前沒有測試。新增測試：已登入 Member 請求有 3 則評價（各有投票）的課程，以 query log 斷言請求期間 SQL 字串含 `review_votes` 的查詢恰好 1 次（只過濾 `review_votes`，不計全部查詢；`publicList` 另有 offer、distribution、avg 查詢）（不隨評價數增加），且自己投過票的評價 `has_voted` 為 true
- [x] 4.7 [整合測試] 「三種排序」沿用既有測試 `test_public_list_sort_by_helpful`、`test_public_list_sort_by_rating`、`test_public_list_sort_by_newest`（`tests/Feature/ReviewTest.php`），確認在 4.1 修改後仍通過

## 5. 文件與收尾

- [x] 5.1 [後端] `app/Docs/PublicApiDoc.php`：`/diving-offers` 的 `per_page` 說明改為「預設 12，範圍 1–50，超出範圍會截斷」且 `@OA\Schema` 改為 `default=12, minimum=1, maximum=50`；`q`／`region`／`tag` 註明最多 100 字元且 `@OA\Schema` 加 `maxLength=100`；補 422 回應（`ApiErrorResponse`）。`/diving-offers/{id}/reviews` 的 `per_page` 說明改為「預設 20，範圍 1–50，超出範圍會截斷」且 `@OA\Schema` 改為 `default=20, minimum=1, maximum=50`
- [x] 5.2 [後端] 更新 `docs/analysis/2026-12-21-public-listing-input-hardening-todo.md`：P1、P2 標記完成；P3 標記「驗證已完成、LIKE 跳脫不做（理由見本 change design）」；新增後續項目「公開端點 rate limit（含快取 key 膨脹向量：不同 `q`／`page` 仍會產生新 key；`trustProxies(at: ['*'])` 下需確認 IP 來源才能依 IP 限流；確認正式環境 Redis 的 `maxmemory` 與 eviction policy，避免波及共用的帳號鎖定與 session）」與「評價列表 sort 的 Swagger 描述錯誤」
- [x] 5.3 [整合測試] 容器內執行 `php artisan test` 全數通過；`./vendor/bin/pint --test` 檢查本次變更的檔案；`php artisan l5-swagger:generate` 成功，並檢查產出的 `storage/api-docs/api-docs.json`：`/diving-offers` 的 `per_page` schema `default` 為 12、`/diving-offers/{id}/reviews` 的 `per_page` schema `default` 為 20、兩者 `minimum` 1／`maximum` 50、`/diving-offers` 的 `q`／`region`／`tag` 的 `maxLength` 為 100、`/diving-offers` 含 422 回應（檢查完 `git checkout storage/api-docs/api-docs.json`，不提交產物）
- [x] 5.4 [整合測試・人工] 部署後在正式環境確認：`GET /api/diving-offers?per_page=-1` 回 1 筆；`GET /api/diving-offers?q[]=x` 回 422 且 `status` 為 false；課程列表頁搜尋與分頁正常（2026-12-21 PR #88 部署後確認，三項皆正常）
