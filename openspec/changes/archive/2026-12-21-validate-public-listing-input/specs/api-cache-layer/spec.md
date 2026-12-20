## MODIFIED Requirements

### Requirement: 課程列表快取

`GET /api/diving-offers` SHALL 快取搜尋結果，TTL 3 分鐘，並使用 `diving_offers` tag 管理失效。Cache key MUST 只由正規化後的 `q`、`region`、`tag`、`per_page`、`page` 組成（`per_page`、`page` 依「課程列表 API」的規則正規化；`q`、`region`、`tag` 未帶入或為空字串時視為未篩選），其他 query 參數不影響 cache key；驗證失敗（HTTP 422）的請求 MUST NOT 寫入快取。快取內容 MUST 只包含純量與陣列（不存物件），使得在會序列化的快取 store（如 Redis）上命中快取時，回傳內容與未命中時完全相同。

#### Scenario: 相同搜尋條件命中快取

- **WHEN** 同樣的搜尋參數（region、tag、keyword 等）在 3 分鐘內再次請求
- **THEN** 系統從 Redis 回傳，不執行 DB 查詢

#### Scenario: 命中快取時回傳內容與未命中時一致

- **GIVEN** 快取 store 會序列化寫入的值，且有 2 門公開課程
- **WHEN** 未登入使用者以相同參數連續兩次呼叫 `GET /api/diving-offers`
- **THEN** 兩次都回 200，`data` 為長度 2 的陣列、`meta` 相同，且兩次回應 body 完全相同

#### Scenario: 無關參數不產生新的快取

- **GIVEN** 未登入使用者已呼叫過一次 `GET /api/diving-offers`
- **WHEN** 接著呼叫 `GET /api/diving-offers?x=1` 與 `GET /api/diving-offers?x=2`
- **THEN** 兩次都回 200，且都不查詢 `diving_offers` 資料表（命中第一次請求建立的快取）

#### Scenario: 正規化後相同的分頁參數共用同一筆快取

- **GIVEN** 未登入使用者已呼叫過一次 `GET /api/diving-offers?per_page=50`
- **WHEN** 接著呼叫 `GET /api/diving-offers?per_page=51` 與 `GET /api/diving-offers?per_page=999`
- **THEN** 兩次都回 200，且都不查詢 `diving_offers` 資料表

#### Scenario: 不同頁碼不共用快取

- **GIVEN** 有 3 門公開課程，未登入使用者已呼叫過 `GET /api/diving-offers?per_page=1&page=2abc`（正規化為第 1 頁）
- **WHEN** 接著呼叫 `GET /api/diving-offers?per_page=1&page=2`
- **THEN** 回 200，`meta.current_page` 為 2，`data` 為第 2 頁的課程（不是第 1 頁的快取內容）

#### Scenario: 正規化後相同頁碼共用快取

- **GIVEN** 有 3 門公開課程，未登入使用者已呼叫過 `GET /api/diving-offers?per_page=1&page=2abc`（正規化為第 1 頁）
- **WHEN** 接著呼叫 `GET /api/diving-offers?per_page=1&page=1`、`?per_page=1&page=0`、`?per_page=1&page=abc`
- **THEN** 三次都直接回傳快取結果，不查詢 `diving_offers`

#### Scenario: Provider 異動課程時清除快取

- **WHEN** Provider 成功新增、修改或刪除課程（`POST/PUT/DELETE /api/provider/offers`）
- **THEN** 系統呼叫 `Cache::tags(['diving_offers'])->flush()` 清除所有課程列表快取，下次請求重新查詢
