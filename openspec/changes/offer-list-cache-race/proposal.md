# Proposal

## Why

公開課程列表（`GET /api/diving-offers`）在 cache miss 時，會先查資料庫、再把結果寫入快取（`Cache::tags(['diving_offers'])->remember(..., 180, ...)`）。如果某個列表請求在狀態變更 commit 之前查到舊資料，卻在 `Cache::tags(['diving_offers'])->flush()` 之後才寫回，舊列表就會被重新快取，最長 180 秒。這段期間，連清除之後才開始的請求也會讀到舊列表。Laravel 的 tagged cache 在清除後仍接受寫回（Redis 以 tag 名稱決定命名空間；array store 的寫回則用清除後的新命名空間），所以清除本身擋不住這個競態。

這個競態影響全部 6 個清除點：教練審核通過與駁回、教練新增／修改／刪除課程，以及管理員停用／啟用教練。S1（`enforce-account-deactivation`）已經在 `admin-user-management` 與 `provider-verification` 規格中，把它列為已知限制，並約定另開 change 統一處理。本 change 就是那個 change。

## What Changes

- 公開課程列表的快取 key 加入「列表世代 token」。token 是一個隨機字串，存在一個不設 TTL 的快取項目中。列表請求在查詢資料庫**之前**先讀 token，並把它組進 key。
- 6 個清除點不再呼叫 `Cache::tags(['diving_offers'])->flush()`，改為在資料變更 commit 之後，把 token 換成新的隨機值。舊請求即使在換 token 之後才寫回，也只會寫到舊 token 的 key，之後的請求不會再讀到；舊 key 依 180 秒 TTL 自然過期。
- 不再使用 cache tag 管理列表快取，正式環境也就不再要求 cache store 必須支援 tag。
- 移除 S1 在 `admin-user-management` 與 `provider-verification` 規格中加註的已知限制。
- 抽出共用的 `App\Services\OfferListCache`，負責組 key 與換 token，避免 6 個清除點各寫一次。
- 失敗語意維持原狀：`AccountStatusService` 的失效動作仍是 commit 後 best-effort（失敗只 `report()`）；其他 5 個清除點原本沒有 try/catch，這次也不改。

不影響 API 回應格式，也不影響前端行為。列表的內容、分頁與 180 秒 TTL 都不變。

## Capabilities

### New Capabilities

（無）

### Modified Capabilities

- `api-cache-layer`：「課程列表快取」改為以世代 token 失效，取代 `diving_offers` tag 與 `flush()`；新增「查詢期間發生失效時不得把舊結果寫回可讀取的位置」的要求。
- `admin-user-management`：「管理員啟用/停用教練帳號」移除快取競態的已知限制，清除成功時列表一律反映新狀態。
- `provider-verification`：「Admin 審核佇列與裁決」的失效描述改為不綁定 `flush()`，並補上查詢期間發生裁決的情境；「未通過審核教練的課程不對公開端點曝光」移除已知限制。

## Impact

- 程式碼：`app/Http/Controllers/API/DivingOfferController.php`（index）、`ProviderOfferController.php`（store／update／destroy）、`AdminVerificationController.php`（approve／reject）、`app/Services/AccountStatusService.php`（flushOfferCache）、新增 `app/Services/OfferListCache.php`。
- 測試：`tests/Feature/DivingOfferCacheTest.php`、`DivingOfferListingTest.php`、`AdminUserManagementTest.php` 中直接引用 `Cache::tags(['diving_offers'])` 或舊 key 格式的斷言需改用新的 key；另外新增可控制時序的競態測試。
- 部署：沒有 migration、沒有 queued 類別異動。部署後舊的 tagged 快取項目不再被讀取，最多 180 秒後過期。
- 不在範圍內：評價分布快取（`offer_review_distribution_{id}`）、`admin_stats` 快取；評價、封面圖片等不清除列表快取的既有異動（原本就是最長 180 秒後反映）。
