# Proposal

## Why

Laravel 11 的安全性修補已於 2026-03 結束，目前正式環境（PHP 8.2 + Laravel 11.44.7）不再收到框架安全更新。同時三處 PHP 版本不一致（Dockerfile 與 GitHub CI 為 8.2，Gitea CI 為 8.4），CI 綠燈不代表正式環境可跑。本次一次升到 PHP 8.4 + Laravel 13，也滿足 2027 Q1 Laravel 14 的 PHP 8.4 最低需求。分析細節見 `docs/analysis/2026-12-18-php84-laravel13-upgrade.md`。

## What Changes

- 執行環境統一為 PHP 8.4：`Dockerfile`（`php:8.4-fpm`）、`.github/workflows/test.yml`、`composer.json`（`"php": "^8.4"`）；`.gitea/workflows/test.yml` 原本已是 php84，不改
- 框架分兩段升級：Laravel 11 → 12 → 13，搭配 `phpunit` 10 → 11 → 12、`laravel/tinker` ^3.0、`darkaonline/l5-swagger` ^11.0，其餘套件以 `composer update -W` 結果為準
- 測試的 `@dataProvider` docblock 改成 `#[DataProvider]` attribute（PHPUnit 12 不再讀 docblock，否則測試會靜默少跑）
- 評價分布快取（`ReviewController::publicList`）與課程列表快取（`DivingOfferController::index` 的 `items`，規劃時新發現，分析文件只列了前者）改成存純陣列，不再存 Collection 物件；並在 `config/cache.php` 明確設定 `'serializable_classes' => false`。這個值是 L13 新版骨架設定檔裡的預設，但本專案的 `config/cache.php` 是 L11 留下來的，沒有這個 key，升級框架不會自動補上
- **順帶修正既有 bug**：`ReviewController::publicList` 用 `Collection::merge()` 合併星等預設值，數字鍵會被重新編號，回傳 `[0,0,0,0,0,2,1]` 而非 `{"1":0,"2":0,"3":2,"4":0,"5":1}`，前端星等長條因此顯示錯誤。因為同一行本來就要改，所以一起修（使用者 2026-12-18 決定）
- 新增執行環境一致性測試，防止三處 PHP 版本日後又不同步
- 除上述 `distribution` 修正外，**不改變**任何 API 路徑、回應格式、Swagger 輸出（需 diff `api-docs.json` 確認），也沒有新的 migration

## Capabilities

### New Capabilities

- `runtime-platform`：應用程式的 PHP 執行環境版本，以及正式 image、CI、Composer 宣告三處版本一致的要求

### Modified Capabilities

- `api-cache-layer`：「課程列表快取」新增要求：快取內容只能是純量與陣列，命中快取時回傳內容與未命中時相同。「評價分布快取」新增要求：`distribution` 是以星等 1–5 為鍵的物件、數值正確；命中快取時回傳內容必須與未命中時完全相同，並且要在會序列化的快取 store 上成立

## Impact

- **受影響主規格**：`api-cache-layer`（修改）；新增 `runtime-platform`。其餘規格行為不變，靠現有測試全綠來保證
- **API 回應格式／前端**：只有 `GET /api/diving-offers/{id}/reviews` 的 `data.summary.distribution` 從錯誤的陣列變成以星等為鍵的物件。這本來就是前端（`CourseDetailView.vue`、`coach/ReviewsView.vue` 用 `distribution[star]` 取值）預期的格式，所以前端不用改、也不用 rebuild，修正後星等長條會變成正確顯示。其餘回應格式不變
- **程式碼**：`composer.json`、`composer.lock`、`Dockerfile`、`.github/workflows/test.yml`、`app/Http/Controllers/API/ReviewController.php`（`publicList` 的 distribution 快取）、`config/cache.php`（`serializable_classes`）、`app/Http/Controllers/API/DivingOfferController.php`（`index` 的列表快取）、`tests/Unit/Enums/BookingStatusTest.php`、`tests/Unit/Models/BookingTransitionTest.php`；升級工具可能更動的 `config/*`、`bootstrap/*`
- **部署**：需要重建 app image（PHP base image 換了）；merge 到 master 會自動部署，所以部署前要先把舊 image 標成可回滾的 tag 並備份 DB；上線後立刻針對性清除課程列表與評價分布快取（舊快取裡是序列化的 Collection 物件；不用 `cache:clear`，以免清掉帳號鎖定狀態），並在低流量時段 merge
- **相依**：`composer.lock` 大幅變動；l5-swagger 跨兩個 major 版本
