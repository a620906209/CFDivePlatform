# PHP 8.4 + Laravel 13 升級注意事項與待辦

> 建立日期：2026-12-18
> 現況：PHP 8.2 + Laravel 11.44.7（Laravel 11 安全性修補已於 2026-03 結束）
> 目標：**PHP 8.4 + Laravel 13**，分兩段升級（11 → 12 → 13），預估 9–13 小時

---

## 一、摘要

- 選 **PHP 8.4** 而非 8.3：Laravel 13 支援 PHP 8.3–8.5，但預計 2027 Q1 推出的 Laravel 14 最低要求 8.4，現在一次到位。
- 整體風險 **中低**：程式碼沒有掃到 PHP 8.4 deprecation 熱點，主要工作量在套件版本跳級，以及統一 Docker / CI 三處 PHP 版本。
- 原則：**一次只改一層**（先 PHP → 再框架 → 再套件），每一步跑完全部測試（約 247 個）才往下。

## 二、現況盤點

| 位置 | 目前 | 升級後 |
|------|------|--------|
| `composer.json` | `"php": "^8.2"`、`laravel/framework: ^11.0` | `"php": "^8.4"`、`^13.0` |
| `composer.lock` platform | `php: ^8.2` | 重新產生 |
| `Dockerfile`（app 階段） | `FROM php:8.2-fpm` | `FROM php:8.4-fpm` |
| `.github/workflows/test.yml` | `php-version: '8.2'` | `'8.4'` |
| `.gitea/workflows/test.yml` | Alpine `php84-*` | 不用改 |

| 套件 | 鎖定版本 | Laravel 13 需要 |
|------|----------|-----------------|
| laravel/framework | 11.44.7 | ^13.0 |
| phpunit/phpunit | 10.5.46 | ^12.0（L12 階段用 ^11.0） |
| laravel/tinker | 2.10.1 | ^3.0 |
| darkaonline/l5-swagger | 9.0.1 | ^11.0（支援 `^13.0 \|\| ^12.1 \|\| ^11.44`） |
| sanctum / reverb / socialite / sentry-laravel / collision / laravel-ignition | — | 未查證，以 `composer update -W` 結果為準 |

Redis 使用 predis（純 PHP），Dockerfile 不需要 pecl 編譯 redis extension。

## 三、本次升級必須處理

- [x] **`ReviewController.php:42` cache 存放 Collection 物件**
  已改成閉包回傳 `->all()` 純陣列，並在 `config/cache.php` 明確加上 `'serializable_classes' => false`（有測試鎖住）。
  實測結論：array store 設 `serialize => true` 時同樣受 `serializable_classes` 限制（物件會還原成 `__PHP_Incomplete_Class`），所以測試可用序列化的 array store 重現。
- [x] **規劃時額外發現：`DivingOfferController::index` 也快取了 Collection**
  `items` 欄位原本存 Collection，同樣會在 L13 + Redis 還原失敗；已改成 `->values()->all()`。
- [x] **規劃時額外發現：評價分布 `merge()` 重新編號 bug**
  `collect([1=>0,...,5=>0])->merge($distRaw)` 會讓數字鍵被重新編號（回傳 `[0,0,0,0,0,2,1]` 而非以星等為鍵）；已改成 `->replace($distRaw)->all()`。
- [x] **PHPUnit docblock 改 attribute**（PHPUnit 12 不再讀 docblock）
  - `tests/Unit/Enums/BookingStatusTest.php:30` `@dataProvider validStringProvider`
  - `tests/Unit/Models/BookingTransitionTest.php:132` `@dataProvider terminalStatuses`
  - 改成 `#[DataProvider('...')]`，provider 方法需為 `public static`
- [x] **l5-swagger 9 → 11**（l5-swagger 11 預設 analyser 只讀 attribute，造成 `Required @OA\Info() not found`；已加 `doctrine/annotations` 並由 `AppServiceProvider` 注入 docblock analyser，before/after 只差欄位排序）：升級前後各跑一次 `php artisan l5-swagger:generate`，diff `api-docs.json`
- [x] **統一三處 PHP 版本為 8.4**（Dockerfile、GitHub CI、composer.json）

已確認不受影響：`HasUuids` 改 UUIDv7（未使用）、MySQL `upsert` 空 `uniqueBy`（未使用）、`VerifyCsrfToken` 改名（未直接引用）、PHP 8.4 隱式 nullable 參數（未掃到）。

## 四、升級步驟

1. **建立基準（0.5h）**：開 `upgrade/php84-laravel13` 分支，跑 `php artisan test` 記下通過數；保存 `api-docs.before.json`
2. **只換 PHP（1.5h）**：改 Dockerfile / composer.json / GitHub CI → `composer update --lock` → 重建 image → 跑測試
3. **升 Laravel 12（2–3h）**：`laravel/framework ^12.0`、`phpunit ^11.0`，順便改 2 處 `@dataProvider` → `composer update -W` → 跑測試
4. **升 Laravel 13（3–4h）**：`laravel/framework ^13.0`、`phpunit ^12.0`、`tinker ^3.0`、`l5-swagger ^11.0` → `composer update -W` → 修 ReviewController cache → 跑測試
5. **比對 API 文件（1h）**：重新 generate，與 before 版 diff
6. **部署驗證（1–2h）**：VPS 起 staging container，跑 `deploy.yml` 的 migrate / config:cache / route:cache / event:cache，手動測 OAuth、Reverb、S3 上傳、Sentry

## 五、驗證清單

- [x] 測試通過數與基準相同，且沒有新的 deprecation 警告（2026-12-21：基準 257 全數仍通過，加上新增測試共 280 passed／749 assertions；`--display-deprecations` 無警告）
- [ ] GitHub CI 與 Gitea CI 都在 PHP 8.4 全綠（2026-12-21：Gitea CI 已全綠；GitHub 鏡像尚未同步，未驗證）
- [x] 評價分佈 API 連續呼叫兩次（第二次走 cache）回傳一致
- [x] `api-docs.json` diff 無差異或差異已確認（僅 key 順序不同，正式環境 72 paths 與升級前相同）
- [x] Google OAuth 登入與 token refresh 正常
- [x] Reverb WebSocket 可連線、收到廣播
- [x] queue-worker、scheduler container 啟動無錯誤 log
- [x] Sentry 收得到測試錯誤

**回滾**：（2026-12-21 實際未執行：merge 後直接自動部署，沒有打 tag 也沒有備份；因為是資安升級，不打算回退）部署前把現有 image tag 成 `cfdive-platform:php82-l11` 並備份 MySQL。本次沒有新 migration，回滾＝切回舊 image + `docker compose up -d`。上線後清一次 Redis cache。

---

## 六、待辦：不影響本次升級，但建議修改

| 優先 | 項目 | 說明 |
|------|------|------|
| 完成 | ~~鎖住 `zircote/swagger-php` 在 8.0 以前~~（2026-12-21 已在 `composer.json` 加 `"zircote/swagger-php": "^7.0"`；`l5-swagger` 目前本身要求 `^6.12 \|\| ^7.0`，此鎖防止其後續版本放寬） | 目前靠 `DocBlockAnnotationFactory` 解析 `app/Docs` 的 docblock（見 `AppServiceProvider::registerSwaggerDocBlockAnalyser`），該類別在 swagger-php 8.0 移除。未鎖版本時，任何一次 `composer update` 都可能讓 deploy.yml 的 `l5-swagger:generate` 失敗。在 `composer.json` 加 `"zircote/swagger-php": "<8.0"`，直到完成下方 attribute 遷移 |
| 完成 | ~~CI 加 `l5-swagger:generate` smoke 步驟~~（2026-12-21 已加入 Gitea 與 GitHub 的 `test.yml`，產生後檢查 `paths` 數量大於 0） | 本次 Swagger 產生失敗是 strict-reviewer 發現的，CI 擋不住；正式環境只有部署時才會執行。在 Gitea／GitHub CI 測試後加一步 `php artisan l5-swagger:generate`，並確認輸出包含 paths |
| 高 | 確認 OPcache 是否真的有啟用 | `docker/php/local.ini` 有 OPcache 調校（2026-06-11 效能優化 O1.1），但 Dockerfile 的 `docker-php-ext-install` 沒有 `opcache`。官方 PHP image 的 opcache 需另外安裝/啟用，ini 設定可能沒生效。驗證：`docker compose exec app php -m \| grep -i opcache`，若沒有就加入 `docker-php-ext-install opcache` |
| 高 | Swagger docblock 遷移成 attribute | 共 1,459 個 `@OA\` 註解分布在 10 個檔案。swagger-php 6.11 起對 docblock 發出 deprecation，預計 8.0 移除。可按 controller 分批遷移成 `#[OA\...]` |
| 中 | 固定 Composer 版本 | Dockerfile 用 `COPY --from=composer:latest`，每次 build 可能拿到不同版本，改成 `composer:2.x` 這類固定 tag |
| 中 | 合併兩份 CI 設定 | `.github/workflows/test.yml` 與 `.gitea/workflows/test.yml` 各自維護 PHP 版本與步驟，容易再度不同步。考慮只保留一份為主，或抽出共用 script |
| 中 | Gitea CI 加快速度 | 每次都 `apk add` 安裝 php84 並用 curl 下載 composer，可改用預先建好的 runner image，並快取 `vendor/` |
| 中 | CI 加入靜態分析 | 導入 Larastan（level 5 起步）與 Rector dry-run，提早抓型別錯誤與未來 PHP 版本的 deprecation |
| 低 | 避免把物件存入 cache | 本次只修 ReviewController，之後的 cache 一律存陣列或純量，順應 L13 的 `serializable_classes` 安全預設 |
| 低 | 評估移除 `spatie/laravel-ignition` | 有 Sentry + Collision 時可能重複；若阻擋未來升級可直接移除 |
| 低 | 更新 `composer.json` 專案資訊 | `name`、`description` 仍是 `laravel/laravel` skeleton 預設值，`extra.branch-alias` 也還是 `11.x-dev` |
| 低 | 規劃 Laravel 14 | 預計 2027 Q1 推出，最低 PHP 8.4（本次升級後 runtime 已符合） |

## 參考資料

- [Laravel 13 Upgrade Guide](https://laravel.com/docs/13.x/upgrade)
- [Laravel 12 Upgrade Guide](https://laravel.com/docs/12.x/upgrade)
- [Laravel Release Notes](https://laravel.com/docs/13.x/releases)
- [Laravel 14（PHP 8.4 最低需求）](https://laravel-news.com/laravel-14)
- [darkaonline/l5-swagger on Packagist](https://packagist.org/packages/darkaonline/l5-swagger)
- [swagger-php 6.11.0 release](https://newreleases.io/project/packagist/zircote/swagger-php/release/6.11.0)
