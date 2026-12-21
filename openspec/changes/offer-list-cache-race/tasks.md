# Tasks

## 1. 先寫會失敗的競態測試（紅燈）

- 共用的時序控制（1.1–1.3）：以 `DB::listen` 監聽，在「列表請求讀完資料」時觸發一次變更，觸發點依情境決定：
  - 變更前列表有資料（1.1 修改標題、1.2 停用、1.3 撤銷）：分頁會先執行筆數查詢（`count(*)`），再執行取資料查詢。觸發點是**取資料查詢**，辨識方式為 SQL 以 `from "diving_offers"` 查詢、含 `limit`、不含 `count(`。只在筆數查詢後觸發的話，取資料查詢已經讀到新狀態，舊程式碼也會通過，測不出競態。
  - 變更前列表沒有資料（1.3 通過審核）：筆數為 0 時不會執行取資料查詢，觸發點是 `diving_offers` 的**筆數查詢**（含 `count(`）。
  - callback 先把旗標設為已觸發再執行變更，避免變更本身的查詢再次觸發（toggle 與 update 內部也會查詢）；測試結尾斷言觸發次數恰好為 1，確保觸發點真的被命中。
  - 在本 group 內，失效先呼叫現有的 `Cache::tags(['diving_offers'])->flush()`；group 2 完成後改為 `OfferListCache::invalidate()`。

- [x] 1.1 [整合測試] `tests/Feature/DivingOfferCacheTest.php` 新增 `test_offer_update_during_list_generation_is_not_served_after_invalidation`：對應 api-cache-layer「查詢期間發生失效，舊結果不會被之後的請求讀到」。callback 內修改 C 的標題並使列表快取失效；斷言第二次 `GET /api/diving-offers` 的 `data` 中，C 的標題為修改後的值。
- [x] 1.2 [整合測試] `tests/Feature/AdminUserManagementTest.php` 新增 `test_deactivating_provider_during_list_generation_hides_offer_from_later_lists`：對應 admin-user-management「列表查詢期間停用教練，之後的列表不含其課程」。callback 內呼叫 `app(AccountStatusService::class)->toggleActive($provider)`；斷言第二次列表不含 P 的課程。
- [x] 1.3 [整合測試] `tests/Feature/AdminVerificationTest.php` 新增 `test_rejecting_provider_during_list_generation_hides_offer_from_later_lists` 與 `test_approving_provider_during_list_generation_shows_offer_in_later_lists`：對應 provider-verification 的兩個「列表查詢期間…」scenario。callback 內更新 `ProviderProfile::verification_status`，再使列表快取失效（失效呼叫方式同上）。
- [x] 1.4 在容器執行 1.1–1.3，確認在現有程式碼上**全部失敗**，且失敗原因是「第二次列表含舊資料」的斷言失敗，而不是例外、觸發次數不為 1 或其他錯誤；在工作紀錄寫下每項的失敗訊息。任何一項通過或因其他原因失敗，代表沒有重現競態，先修正測試，不進入 group 2。

## 2. 實作世代 token

- [x] 2.1 [後端] 新增 `app/Services/OfferListCache.php`：
  - `key(array $params): string`：以 `Cache::rememberForever(self::GENERATION_KEY, fn () => (string) Str::uuid())` 取得 token，回傳 `diving_offers:{token}:{md5(serialize($params))}`。
  - `invalidate(): void`：以 `Cache::forever(self::GENERATION_KEY, (string) Str::uuid())` 寫入新 token。
- [x] 2.2 [後端] `DivingOfferController::index`：注入 `OfferListCache`，把 `Cache::tags(['diving_offers'])->remember($cacheKey, 180, ...)` 改為 `Cache::remember($offerListCache->key($params), 180, ...)`。`$params` 沿用現有正規化後的五個參數，`key()` 必須在 `remember` 之前求值。
- [x] 2.3 [後端] `ProviderOfferController::store`、`update`、`destroy` 與 `AdminVerificationController::approve`、`reject`：以建構子注入 `OfferListCache`，把 `Cache::tags(['diving_offers'])->flush()` 換成 `$this->offerListCache->invalidate()`。呼叫位置與失敗語意不變。
- [x] 2.4 [後端] `AccountStatusService`：以建構子注入 `OfferListCache`，`flushOfferCache()` 的內容改為 `$this->offerListCache->invalidate()`。保留方法名稱與 try/catch + `report()`。
- [x] 2.5 [後端] 確認 `app/` 內已沒有 `Cache::tags(['diving_offers'])`（以 grep 檢查並記錄結果）。
- [x] 2.6 [整合測試] 把 1.1、1.3 callback 內的失效改為 `app(OfferListCache::class)->invalidate()`，並在 1.1 加上順序斷言：請求前先確認 `Cache::has(OfferListCache::GENERATION_KEY)` 為 false，callback 內（執行變更之前）斷言它已為 true，證明 token 在查詢資料庫之前就已讀取（遺失時建立）。這項斷言對應 api-cache-layer「列表請求 MUST 在查詢資料庫之前讀取 token」。在容器執行 1.1–1.3，確認**全部通過**。

## 3. 更新既有測試並補齊 scenario

- [x] 3.1 [整合測試] `tests/Feature/DivingOfferCacheTest.php`：`listCacheKey()` 改為透過 `app(OfferListCache::class)->key([...])` 取得 key，`Cache::tags(['diving_offers'])->has(...)` 改為 `Cache::has(...)`。以下既有測試需維持通過，並對應 api-cache-layer 的同名 scenario：命中快取、序列化一致、無關參數、`per_page` 正規化、不同頁碼、相同頁碼正規化。
- [x] 3.2 [整合測試] `DivingOfferCacheTest` 的 `test_provider_creating/updating/deleting_an_offer_clears_cached_list`：對應「Provider 異動課程時清除快取」。改為斷言行為：暖快取後異動（回應 201／200／200），第二次 `GET /api/diving-offers` 反映新增、修改、刪除的結果；不再檢查 tag。
- [x] 3.3 [整合測試] `DivingOfferCacheTest` 新增 `test_invalidation_replaces_generation_token`：對應「失效時 token 換成新值」。先以 `GET /api/diving-offers` 暖快取並記下當時的 `key($params)`，呼叫 `invalidate()` 後：token 快取值不同、新的 `key($params)` 與舊 key 不同、舊 key 的快取項目仍存在（`Cache::has`），但以相同參數再次 `GET` 會查詢 `diving_offers`（以 `DB::listen` 計數 > 0），證明舊項目不再被讀取。
- [x] 3.4 [整合測試] `DivingOfferCacheTest` 新增 `test_missing_generation_token_is_recreated`：對應「世代 token 遺失時自動重建」。`Cache::forget(OfferListCache::GENERATION_KEY)` 後呼叫列表：回 200、`data` 正確，`Cache::has(GENERATION_KEY)` 為 true。
- [x] 3.5 [整合測試] `tests/Feature/DivingOfferListingTest.php` 第 205–206 行一帶：驗證失敗不寫入快取的斷言改為兩項：
  - 未建立 token：請求前 `Cache::has(OfferListCache::GENERATION_KEY)` 為 false，422 回應後仍為 false。
  - 未寫入任何列表項目：請求期間以 `Event::listen(\Illuminate\Cache\Events\KeyWritten::class, ...)` 記錄所有寫入的 key，斷言其中沒有任何 key 含 `diving_offers`（同時涵蓋 token、新格式列表 key 與舊的 tagged key；只比對這個字串，避開 rate limiter 等其他快取寫入）。
  - 不要在測試中呼叫 `key()` 取 key 再檢查，那樣會自行建立 token，斷言在新舊程式碼上都會通過。對應 api-cache-layer「課程列表快取」中 422 不寫入快取的要求。
- [x] 3.6 [整合測試] `tests/Feature/AdminVerificationTest.php` 新增 `test_approve_makes_offer_visible_in_cached_list` 與 `test_reject_hides_offer_from_cached_list`：對應 provider-verification「通過審核」與「撤銷已通過教練」。暖快取 → 呼叫 approve／reject 端點（回 200）→ 列表立即反映。這兩項同時驗證 controller 有呼叫 `invalidate()`，補足 1.3 直接改資料的部分。
- [x] 3.7 [整合測試] `tests/Feature/AdminUserManagementTest.php` 既有的「停用／重新啟用後列表立即更新」「清除失敗不影響 toggle 結果（含 179／181 秒）」「清除在 commit 之後」測試維持通過，不需修改；若因 key 格式變更而失敗，只調整取 key 的方式，不改斷言。
- [x] 3.8 [整合測試] `tests/Feature/DivingOfferVisibilityTest.php` 既有測試維持通過，對應 provider-verification「未通過審核教練的課程不對公開端點曝光」的四個 scenario。
- [x] 3.9 [整合測試] 失效順序：對 Provider 三種異動與 Admin 兩種裁決，各驗證「換 token 時資料已寫入」，對應 api-cache-layer「使列表快取失效的動作 MUST 在資料變更 commit 之後」與 provider-verification「裁決後 SHALL 使公開課程列表快取失效」。
  - 測試放在 `tests/Feature/DivingOfferCacheTest.php`（`test_provider_{store,update,destroy}_invalidates_after_write`）與 `tests/Feature/AdminVerificationTest.php`（`test_{approve,reject}_invalidates_after_write`）。
  - 以 `$this->mock(OfferListCache::class)` 取代容器中的服務，`invalidate()` 設為 `once()`，並以 `andReturnUsing` 在被呼叫的當下斷言：
    - `DB::transactionLevel()` 等於測試開始時記下的基準值（沿用 `AdminUserManagementTest` 第 200–220 行的做法；`RefreshDatabase` 會讓基準值不是 0）。
    - 以新的查詢獨立讀到新狀態：store 為新課程已存在、update 為標題已是新值、destroy 為課程已不存在、approve／reject 為 `ProviderProfile::verification_status` 已是新值。
  - 端點回應 201／200，且斷言 callback 實際執行過一次（計數器），避免 mock 未被呼叫時測試空轉通過。
  - mutation 檢查：暫時把任一個 controller 的 `invalidate()` 移到寫入之前，確認對應測試失敗，再還原；在工作紀錄寫下結果。

## 4. 驗證

- [ ] 4.1 容器執行完整 `php artisan test`，0 failed、0 skipped。
- [ ] 4.2 容器執行 `./vendor/bin/pint --test`（改到的檔案，以整個檔案為單位）；有格式變動時另開 `style:` commit。
- [ ] 4.3 容器執行 `./vendor/bin/phpstan analyse --memory-limit=1G`，不新增 baseline 與 ignore。
- [ ] 4.4 `openspec validate --specs --strict` 通過。
- [ ] 4.5 PR 描述包含：沒有 migration；部署後舊的 tagged 快取最多 180 秒後過期，可選擇執行 `php artisan cache:prune-stale-tags`；測試使用 array store，Redis 上的行為以第 5 組人工確認；本 change 移除 S1 的已知限制。

## 5. 正式環境人工驗證（merge 後）

- [ ] 5.1 部署後開啟公開課程列表，再以測試教練修改一門課程標題，重新整理列表，標題立即更新。
- [ ] 5.2 管理員停用該測試教練，重新整理列表，其課程立即消失；重新啟用後立即恢復。
- [ ] 5.3 在 VPS 以 `php artisan tinker` 執行 `Cache::get('diving_offers:generation')`，確認有值；完成 5.1 後再查一次，值已改變（只看是否改變，不需要記錄值）。
