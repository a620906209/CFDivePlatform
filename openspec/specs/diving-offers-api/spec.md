# diving-offers-api Specification

## Purpose

定義公開的課程列表與課程詳情 API，支援關鍵字搜尋、地區與標籤篩選、分頁，以及前端開發 origin 的 CORS 設定。

## Requirements

### Requirement: 課程列表 API
後端 SHALL 提供公開的 `GET /api/diving-offers` endpoint，回傳分頁的潛水課程列表，支援關鍵字搜尋與篩選，無需認證即可存取（member、provider、admin、未登入的結果相同）。response 中每筆課程包含 `provider_id` 欄位（可為 null）。

`per_page` SHALL 截斷到 1–50：不是整數（含未帶、非數字、小數、陣列）時使用預設值 12，小於 1 時視為 1，大於 50 時視為 50，不回傳錯誤。`page` 不是正整數時 SHALL 視為 1。`q`、`region`、`tag` 為選填，若有帶入 MUST 是長度不超過 100 字元的字串，否則回傳 HTTP 422 `{ status: false, message: "驗證失敗", errors }`，`errors` 以欄位名稱為鍵；驗證失敗時不查詢課程、不寫入快取。

#### Scenario: 取得全部課程列表
- **WHEN** 客戶端發送 `GET /api/diving-offers` 且不帶任何參數
- **THEN** 回傳 HTTP 200，body 包含 `{ data: [...], meta: { total, per_page, current_page } }`，預設每頁 12 筆，每筆資料含 `provider_id`

#### Scenario: 依關鍵字搜尋課程
- **WHEN** 客戶端發送 `GET /api/diving-offers?q=墾丁`
- **THEN** 回傳 `title` 或 `location` 包含「墾丁」的課程列表

#### Scenario: 依地區篩選課程
- **WHEN** 客戶端發送 `GET /api/diving-offers?region=南部`
- **THEN** 只回傳 `region` 欄位等於「南部」的課程

#### Scenario: 依標籤篩選課程
- **WHEN** 客戶端發送 `GET /api/diving-offers?tag=初學者`
- **THEN** 只回傳 `tag` 欄位包含「初學者」的課程

#### Scenario: 分頁參數
- **WHEN** 客戶端發送 `GET /api/diving-offers?page=2&per_page=6`
- **THEN** 回傳第 2 頁資料，每頁 6 筆，`meta` 包含正確的分頁資訊

#### Scenario: per_page 為負數或 0 時視為 1
- **GIVEN** 有 3 門公開課程
- **WHEN** 未登入客戶端分別發送 `GET /api/diving-offers?per_page=-1` 與 `GET /api/diving-offers?per_page=0`
- **THEN** 兩次都回傳 HTTP 200，`data` 長度為 1，`meta.per_page` 為 1，`meta.total` 為 3

#### Scenario: per_page 超出上限時截斷為 50
- **GIVEN** 有 51 門公開課程
- **WHEN** 未登入客戶端發送 `GET /api/diving-offers?per_page=51`
- **THEN** 回傳 HTTP 200，`data` 長度為 50，`meta.per_page` 為 50

#### Scenario: per_page 不是整數時使用預設值
- **GIVEN** 有 13 門公開課程
- **WHEN** 未登入客戶端分別發送 `GET /api/diving-offers?per_page=abc`、`?per_page=5.5`、`?per_page[]=5`
- **THEN** 三次都回傳 HTTP 200，`data` 長度為 12，`meta.per_page` 為 12

#### Scenario: page 不是正整數時視為第 1 頁
- **GIVEN** 有 3 門公開課程
- **WHEN** 未登入客戶端分別發送 `GET /api/diving-offers?per_page=1&page=0`、`?per_page=1&page=abc`、`?per_page=1&page=2abc`
- **THEN** 三次都回傳 HTTP 200，`meta.current_page` 為 1，`data` 與 `GET /api/diving-offers?per_page=1&page=1` 的 `data` 相同

#### Scenario: 搜尋參數傳陣列時回 422
- **WHEN** 未登入客戶端分別發送 `GET /api/diving-offers?q[]=墾丁`、`?region[]=南部`、`?tag[]=OWD`
- **THEN** 三次都回傳 HTTP 422，body 為 `{ status: false, message: "驗證失敗", errors }`，`errors` 分別包含 `q`、`region`、`tag` 鍵

#### Scenario: 搜尋參數超過 100 字元時回 422
- **WHEN** 未登入客戶端發送 `GET /api/diving-offers?q=` 帶 101 個中文字
- **THEN** 回傳 HTTP 422，`status` 為 false，`errors` 包含 `q` 鍵，且不寫入任何 `diving_offers` 快取

#### Scenario: 搜尋參數剛好 100 字元時正常回傳
- **WHEN** 未登入客戶端發送 `GET /api/diving-offers?q=` 帶 100 個中文字
- **THEN** 回傳 HTTP 200，`data` 為空陣列

---

### Requirement: 課程詳情 API
後端 SHALL 提供公開的 `GET /api/diving-offers/{id}` endpoint，回傳單一課程完整資訊，無需認證即可存取。

#### Scenario: 取得存在的課程詳情
- **WHEN** 客戶端發送 `GET /api/diving-offers/1`（該 id 存在）
- **THEN** 回傳 HTTP 200，body 包含 `{ data: { id, title, location, spot, rating, reviews, price, badges, description, tag, region, created_at } }`

#### Scenario: 課程不存在
- **WHEN** 客戶端發送 `GET /api/diving-offers/99999`（該 id 不存在）
- **THEN** 回傳 HTTP 404，body 包含 `{ message: "課程不存在" }`

---

### Requirement: CORS 允許前端 Origin
後端 SHALL 在 `config/cors.php` 中允許來自前端開發 origin（`http://localhost:5173`）的跨域請求。

#### Scenario: 前端跨域請求課程列表
- **WHEN** 瀏覽器從 `http://localhost:5173` 發送 `GET /api/diving-offers`
- **THEN** 後端回應包含正確的 CORS header，瀏覽器不阻擋請求
