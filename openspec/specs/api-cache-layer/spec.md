# api-cache-layer Specification

## Purpose

定義以 Redis 作為 Laravel 快取驅動，涵蓋 Admin 統計、課程列表、評價分布的快取策略、TTL 與資料異動時的失效時機。

## Requirements

### Requirement: Redis 作為快取驅動

系統 SHALL 使用 Redis 作為 Laravel 快取驅動，取代現有的 `database` driver。

#### Scenario: 環境設定正確

- **WHEN** `.env` 中 `CACHE_STORE=redis`、`REDIS_HOST=redis`（Docker service name）、`REDIS_CLIENT=predis`
- **THEN** `docker-compose up` 後 `php artisan cache:clear` 執行成功，無連線錯誤

#### Scenario: Redis service 在 docker-compose 中存在

- **WHEN** 執行 `docker-compose up`
- **THEN** `redis` container 正常啟動，`cfdive-app` 可連線至 Redis

---

### Requirement: Admin 統計數據快取

`GET /api/admin/stats` SHALL 使用 `Cache::remember()` 快取結果，TTL 5 分鐘，Cache key 為 `admin_stats`。

#### Scenario: 首次請求寫入快取

- **WHEN** Admin 送出 `GET /api/admin/stats`，且快取中無 `admin_stats` key
- **THEN** 系統執行 DB 查詢並將結果寫入 Redis，回傳統計數據

#### Scenario: 後續請求命中快取

- **WHEN** Admin 在 5 分鐘內再次送出 `GET /api/admin/stats`
- **THEN** 系統直接從 Redis 回傳，不執行任何 DB 查詢

#### Scenario: 快取過期後自動重整

- **WHEN** 5 分鐘 TTL 到期後再次請求
- **THEN** 系統重新執行 DB 查詢並更新快取

---

### Requirement: 課程列表快取

`GET /api/diving-offers` SHALL 快取搜尋結果，TTL 3 分鐘，Cache key 包含查詢參數的 hash，並使用 `diving_offers` tag 管理失效。快取內容 MUST 只包含純量與陣列（不存物件），使得在會序列化的快取 store（如 Redis）上命中快取時，回傳內容與未命中時完全相同。

#### Scenario: 相同搜尋條件命中快取

- **WHEN** 同樣的搜尋參數（region、tag、keyword 等）在 3 分鐘內再次請求
- **THEN** 系統從 Redis 回傳，不執行 DB 查詢

#### Scenario: 命中快取時回傳內容與未命中時一致

- **GIVEN** 快取 store 會序列化寫入的值，且有 2 門公開課程
- **WHEN** 未登入使用者以相同參數連續兩次呼叫 `GET /api/diving-offers`
- **THEN** 兩次都回 200，`data` 為長度 2 的陣列、`meta` 相同，且兩次回應 body 完全相同

#### Scenario: Provider 異動課程時清除快取

- **WHEN** Provider 成功新增、修改或刪除課程（`POST/PUT/DELETE /api/provider/offers`）
- **THEN** 系統呼叫 `Cache::tags(['diving_offers'])->flush()` 清除所有課程列表快取，下次請求重新查詢

---

### Requirement: 評價分布快取

`GET /api/diving-offers/{id}/reviews` 的 `distribution`（1–5 星分布統計）SHALL 獨立快取，TTL 10 分鐘，Cache key 為 `offer_review_distribution_{id}`。`distribution` MUST 是以星等 `"1"`–`"5"` 為鍵、該星等評價數為值的物件，沒有評價的星等為 0。快取內容 MUST 只包含純量與陣列（不存物件），使得在會序列化的快取 store（如 Redis）上命中快取時，回傳的 `distribution` 與未命中時完全相同。

#### Scenario: 分布統計命中快取

- **WHEN** 同一課程 reviews 端點在 10 分鐘內再次請求
- **THEN** `distribution` 欄位從 Redis 取得，不執行 `GROUP BY` SQL

#### Scenario: 命中快取時回傳內容與未命中時一致

- **GIVEN** 快取 store 會序列化寫入的值，某課程有 1 則 5 星、2 則 3 星評價
- **WHEN** 未登入使用者連續兩次呼叫 `GET /api/diving-offers/{id}/reviews`
- **THEN** 兩次都回 200，`data.summary.distribution` 皆為 `{"1":0,"2":0,"3":2,"4":0,"5":1}`（五個鍵齊全）

#### Scenario: 多種星等時各星等數值對應正確

- **GIVEN** 某課程有 2 則 3 星、1 則 5 星評價，且分布快取尚未建立
- **WHEN** 未登入使用者呼叫 `GET /api/diving-offers/{id}/reviews`
- **THEN** 回 200，`data.summary.distribution` 恰為 `{"1":0,"2":0,"3":2,"4":0,"5":1}`，不多出其他鍵

#### Scenario: 新增/修改/刪除評價時清除分布快取

- **WHEN** Member 成功新增、修改或刪除某課程的評價
- **THEN** 系統呼叫 `Cache::forget("offer_review_distribution_{offerId}")` 清除對應快取
