# Tasks

## 1. 建立基準

- [x] 1.1 [後端] 從 master 開實作分支，在含 GD 的容器（`cfdive-test-gd`）跑 `php artisan test`，把全套測試的通過數與 assertion 數記在 PR 描述裡；另外分別對 `tests/Unit/Enums/BookingStatusTest.php`、`tests/Unit/Models/BookingTransitionTest.php` 各跑一次 `php artisan test <檔案>`，記下各自的測試數與 assertion 數（給 3.1 比對用）；完成條件：全套與兩個檔案各自都有數字
- [x] 1.2 [後端] `php artisan l5-swagger:generate`，把 `storage/api-docs/api-docs.json` 另存成 `/tmp/api-docs.before.json`（不進版控）；完成條件：檔案存在

## 2. PHP 8.4 與執行環境一致性

- [x] 2.1 [整合測試] 新增 `tests/Unit/RuntimePlatformTest.php`：檢查 `PHP_VERSION_ID >= 80400`、`composer.json` `require.php` 為 `^8.4`，並比對 `Dockerfile` app stage、`.github/workflows/test.yml`、`.gitea/workflows/test.yml` 的 PHP 主次版本與 composer 一致，失敗訊息要包含檔名（對應 runtime-platform「測試執行環境為 PHP 8.4 以上」「Composer 拒絕低於 8.4 的環境」「三處版本一致時通過」）。把「從檔案內容抽出主次版本」和「比對並產生失敗訊息」寫成可以直接餵字串的方法，並斷言從真實檔案抽出的版本都不是空值（避免 regex 抽不到、兩邊都是空字串卻判為一致）；完成條件：在 2.2 之前執行會失敗
- [x] 2.1a [整合測試] `RuntimePlatformTest` 新增漂移測試：分別餵入 `FROM php:8.2-fpm AS app` 的 Dockerfile、`php-version: '8.2'` 的 GitHub workflow、安裝 `php83` 的 Gitea workflow 字串，斷言比對結果為不一致，且訊息分別包含 `Dockerfile`、`.github/workflows/test.yml`、`.gitea/workflows/test.yml`；另外餵一份抽不到版本的內容，斷言判定為失敗而不是通過（對應 runtime-platform「任一處版本漂移時失敗」）；完成條件：測試通過，而且把比對邏輯故意改成永遠回傳一致時，這些測試會失敗
- [x] 2.2 [後端] `Dockerfile` 改 `FROM php:8.4-fpm AS app`、`.github/workflows/test.yml` 改 `php-version: '8.4'`（同時更新「版本對齊」的註解）、`composer.json` 改 `"php": "^8.4"`，執行 `composer update --lock`；完成條件：2.1 通過
- [x] 2.3 [後端] 補充驗證（非 AC 的主要證據，主要證據是 2.1a）：手動把真實的 `Dockerfile` 改回 `php:8.2-fpm` 跑 2.1，確認會失敗且訊息指出 `Dockerfile`，再改回 8.4；完成條件：看到紅燈與正確的檔名
- [x] 2.4 [後端] `docker build --target app` 重建測試 image，跑全部測試；完成條件：通過數 ≥ 1.1 的基準 +（2.1、2.1a 新增的數量），commit

## 3. 升級 Laravel 12

- [x] 3.1 [後端] `tests/Unit/Enums/BookingStatusTest.php:30`、`tests/Unit/Models/BookingTransitionTest.php:132` 的 `@dataProvider` 改成 `#[DataProvider('...')]`，provider 方法改成 `public static`；完成條件：分別對這兩個檔案跑 `php artisan test <檔案>`，各自的測試數與 assertion 數和 1.1 記下的同檔案基準相同
- [x] 3.2 [後端] `composer.json`：`laravel/framework ^12.0`、`phpunit/phpunit ^11.0`，`composer update -W`；依 Laravel 12 升級指南與錯誤訊息調整 `config/*`、`bootstrap/*`；完成條件：在容器內跑全部測試，通過數與第 2 組相同、沒有新的 deprecation 輸出，commit

## 4. 升級 Laravel 13

- [x] 4.1 [後端] `composer.json`：`laravel/framework ^13.0`、`phpunit/phpunit ^12.0`、`laravel/tinker ^3.0`、`darkaonline/l5-swagger ^11.0`，`composer update -W`；依 Laravel 13 升級指南調整設定；完成條件：`composer install` 成功、`php artisan about` 顯示 13.x
- [x] 4.1a [後端] `config/cache.php` 明確加上 `'serializable_classes' => false`（design D3），並新增測試斷言 `config('cache.serializable_classes') === false`（放在 4.3 的快取測試檔即可）；完成條件：測試通過，而且把設定刪掉或改成白名單陣列時測試會失敗
- [x] 4.2 [整合測試] `tests/Feature/ReviewTest.php` 新增：(a) 2 則 3 星 + 1 則 5 星，`data.summary.distribution` 恰為 `{"1":0,"2":0,"3":2,"4":0,"5":1}`；(b) 把 `cache.stores.array.serialize` 設為 true，連續呼叫兩次，兩次的 distribution 都等於上述值，第二次請求不執行含 `GROUP BY` 的查詢（證明真的命中快取），並且 `Cache::get("offer_review_distribution_{id}")` 的型別是 `array`、不是物件（對應 api-cache-layer「多種星等時各星等數值對應正確」「命中快取時回傳內容與未命中時一致」）；完成條件：4.1a 完成後、修 Controller 前執行，兩個測試都失敗。(b) 的紅燈要確認是因為序列化（型別斷言或還原失敗），不是只被 merge bug 擋下來；只看到 merge bug 的紅燈時，依 design D2 排查
- [x] 4.3 [整合測試] `tests/Feature/DivingOfferVisibilityTest.php`（或新的 `DivingOfferCacheTest.php`）新增：`cache.stores.array.serialize` 設為 true，建 2 門公開課程，以相同參數連續呼叫 `GET /api/diving-offers` 兩次，兩次都回 200、`data` 長度 2、body 完全相同，而且第二次請求不執行 `diving_offers` 查詢（`DB::enableQueryLog` 計數，證明真的命中快取）（對應 api-cache-layer「課程列表快取／命中快取時回傳內容與未命中時一致」）；完成條件：修 Controller 前執行會失敗，沒看到紅燈就依 design D2 排查
- [x] 4.3a [整合測試] 補上 api-cache-layer 既有 Scenario 原本缺的測試（MODIFIED 區塊照規定帶進來的 4 個）：(a) 課程列表相同參數第二次請求不執行 `diving_offers` 查詢（`DB::enableQueryLog` 計數）；(b) 已審核的 provider 分別做 `POST`、`PUT`、`DELETE /api/provider/offers`：每個動作前先請求一次列表把快取暖好（並斷言快取已存在），動作成功後再請求列表，斷言分別看得到新課程、看得到修改後的標題、刪掉的課程已經不在列表裡；(c) 評價分布第二次請求不執行含 `GROUP BY` 的查詢；(d) member 新增、修改、刪除評價後，`Cache::has("offer_review_distribution_{id}")` 為 false；完成條件：在 4.4 前後都通過（這些是既有行為，不需要紅燈）
- [x] 4.4 [後端] `ReviewController::publicList` 的 distribution 閉包改成 `collect([1=>0,...,5=>0])->replace($distRaw)->all()`；`DivingOfferController::index` 的 `items` 改成 `->values()->all()`；完成條件：4.2、4.3 通過，既有的 `test_public_list_returns_distribution_with_all_keys` 與 api-cache-layer 其他既有 Scenario 對應的測試仍然通過
- [x] 4.5 [後端] 在容器內跑全部測試，執行 `composer audit` 並把結果貼在 PR 描述；完成條件：通過數 = 第 3 組 + 4.1a、4.2、4.3、4.3a 新增的數量，沒有新的 deprecation，commit
- [x] 4.6 [後端] `php artisan l5-swagger:generate`，與 1.2 的 before 檔 diff；完成條件：沒有差異，或差異只有排序與格式，或剩下的差異已經回報使用者並取得同意（結果：l5-swagger 11 預設只讀 attribute，加 `doctrine/annotations` 並在 `AppServiceProvider` 於 `GeneratorFactory` 取用時注入 docblock analyser 後可產生；與 before 的差異只有欄位排序，72 個 path、所有 key 與值相同）
- [x] 4.7 [後端] 對本次改到的 PHP 檔執行 `./vendor/bin/pint --test <檔案>`；完成條件：通過（不通過就另開 style commit，整個檔案 pint）

## 5. 文件同步

- [x] 5.1 [後端] `openspec/config.yaml` 的 context「後端：Laravel 11」改成 Laravel 13，`CLAUDE.md` 技術棧的「PHP 8.x / Laravel 11.44.7」改成實際升級後的版本；完成條件：`grep -rn "Laravel 11" CLAUDE.md openspec/config.yaml` 剩下的結果都是歷史描述，不是在宣告目前版本
- [x] 5.2 [後端] `docs/analysis/2026-12-18-php84-laravel13-upgrade.md` 第三節勾選已完成的項目，並補上規劃時發現的 `DivingOfferController` 快取與 distribution bug；完成條件：文件內容和實際做的事一致
- [x] 5.3 [後端] `openspec validate upgrade-php84-laravel13 --strict`；完成條件：通過

## 6. 部署前後的人工驗證（使用者執行）

- [ ] 6.1 [整合測試・人工] 本機用 production 模式（不疊加 `compose.override.yml`）`docker compose build && up -d`，依序執行 deploy.yml 的 migrate／config:cache／route:cache／view:cache／event:cache，全部無錯誤；`docker compose exec app php -v` 顯示 8.4；app、queue-worker、scheduler、reverb 容器的 log 沒有錯誤；並執行一次 design Migration Plan 第 3 步的針對性清除指令，確認可以執行且不報錯
  - 未執行：#83 merge 後直接自動部署，未做本機 production 模式演練（2026-12-21）
- [x] 6.2 [整合測試・人工] Push `vps`、等 Gitea CI 跑完，確認 Gitea CI 全綠（GitHub 鏡像 CI 等之後同步鏡像時再確認）
  - 結果：1b39dae（#85）Gitea CI 綠燈；ab57784 的紅燈發生在記憶體修正前
- [ ] 6.3 [整合測試・人工] merge 前在 VPS 上把目前的 app／web image 加上 tag `php82-l11`，`mysqldump` 備份，並確認 Redis queue 沒有積壓的 job
  - 未執行：merge 前沒有打 `php82-l11` tag 也沒有 mysqldump，正式環境已無升級前的回滾點（2026-12-21）
- [x] 6.4 [整合測試・人工] 在低流量時段 merge，自動部署完成後**第一步**執行 design Migration Plan 第 3 步的針對性清除（不要用 `cache:clear`，否則帳號鎖定狀態會被清掉）；確認 `/api/health` 正常
  - 結果：使用者已在 VPS 執行針對性清除；`/health` 的 db／redis／cache 皆 ok；容器 `php -v` 為 8.4、log 無錯誤
- [x] 6.5 [整合測試・人工] 正式環境人工驗證：課程詳情頁的星等分布長條顯示正確（重新整理兩次，第二次走快取）、課程列表重新整理兩次內容相同、Google OAuth 登入與 token refresh、Reverb 聊天室收得到訊息、建立一筆預約並由教練確認、Sentry 收到一筆測試錯誤、`failed_jobs` 沒有部署後新增的紀錄
  - 結果：星等分布與列表兩次請求一致、OAuth／token refresh、Reverb、預約確認、Sentry 皆正常；`queue:failed` 為 No failed jobs found；Swagger 72 paths 與升級前相同

## Workflow follow-up

- 規劃 PR（本分支）merge 之後，另開實作分支執行 `/opsx:apply upgrade-php84-laravel13`
- 實作完成後依序跑 `hardener`（ReviewController／DivingOfferController 的改動）→ `strict-reviewer` → 開 PR
- 上線驗證完成後，另開歸檔 PR（`/opsx:archive`）
