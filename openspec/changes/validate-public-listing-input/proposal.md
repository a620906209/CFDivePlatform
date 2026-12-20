# Proposal

## Why

兩個不需登入的公開列表端點 `GET /api/diving-offers`、`GET /api/diving-offers/{id}/reviews` 沒有驗證輸入：`per_page=-1` 會讓查詢失去 LIMIT、一次回傳全部資料（課程列表的結果還會被快取 180 秒）；課程列表的快取 key 由所有 query 參數組成，任意加無關參數就能產生新快取、讓每次請求都打到資料庫；`q`／`region`／`tag` 沒有型別與長度限制。這些問題在 2026-12-21 對兩個方法執行 hardener 時發現（`docs/analysis/2026-12-21-public-listing-input-hardening-todo.md` P1–P3），升級前就存在。

## What Changes

- 兩個端點的 `per_page` 截斷到 1–50（小於 1 當 1、大於 50 當 50、不是整數時用預設值：課程列表 12、評價列表 20），不回傳錯誤；沿用評價列表既有「超出上限截斷」的規格，補上下限
- 課程列表的 `page` 以與 Laravel paginator 相同的規則正規化（不是正整數時視為 1），並明確傳給 `paginate()`
- 課程列表的 `q`、`region`、`tag` 驗證為字串、最多 100 字元；不符時回 422 `{ status: false, message: '驗證失敗', errors }`（沿用 `AuthController` 的 `Validator::make` 格式）
- 課程列表的快取 key 改為只由正規化後的 `q`、`region`、`tag`、`per_page`、`page` 組成；無關參數不再影響快取
- `app/Docs/PublicApiDoc.php` 兩個端點的 `per_page` 說明改正（目前寫「預設 15」，實際為 12／20），課程列表補上 422 回應
- **不包含**：LIKE 萬用字元 `%`、`_` 跳脫（理由見 design）、公開端點的 rate limit、評價列表 `sort` 參數的 Swagger 描述錯誤（列為後續）

## Capabilities

### New Capabilities

（無）

### Modified Capabilities

- `diving-offers-api`：「課程列表 API」新增 `per_page`／`page` 正規化與 `q`／`region`／`tag` 驗證的行為
- `review-lifecycle`：「評價公開顯示（匿名）」補上 `per_page` 下限與非整數的處理
- `api-cache-layer`：「課程列表快取」的 cache key 改為只由正規化後的參數組成

## Impact

- **程式碼**：`app/Http/Controllers/API/DivingOfferController.php::index`、`app/Http/Controllers/API/ReviewController.php::publicList`、`app/Docs/PublicApiDoc.php`
- **測試**：`tests/Feature/DivingOfferCacheTest.php`（`listCacheKey()` 依賴目前 key 格式，需一起更新）、新增或擴充課程列表與評價列表的 Feature 測試
- **API 回應格式**：成功回應格式不變。行為變更有兩項：
  - `q`／`region`／`tag` 傳陣列或超過 100 字元時，原本回 200（或可能 500），改為回 422
  - `per_page` 小於 1 時，原本回傳全部資料，改為每頁 1 筆
- **前端**：`frontend/src/views/CoursesView.vue` 只送 `page`、`per_page: 12`、`q`、`region`，都在合法範圍內，不需修改；搜尋框輸入超過 100 字元時會收到 422，畫面顯示既有的「無法載入課程」錯誤訊息
- **快取**：部署後舊格式的 key 不會再被讀取，TTL 180 秒後自然過期，不需手動清除
- **相依套件、資料庫**：無
