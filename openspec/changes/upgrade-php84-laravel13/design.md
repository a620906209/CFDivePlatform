# Design

## Context

動機見 proposal.md。影響做法的現況：

- 版本分散在三處：`Dockerfile` app stage `FROM php:8.2-fpm`、`.github/workflows/test.yml` `php-version: '8.2'`、`.gitea/workflows/test.yml` Alpine `php84-*`（已是 8.4）。`composer.json` `"php": "^8.2"`
- 專案結構已是 Laravel 11 精簡骨架（`bootstrap/app.php` 註冊 middleware alias），L12／L13 沒有強制的結構遷移
- push master 會觸發 `.gitea/workflows/deploy.yml` 自動部署（build-then-up，見 `image-baked-deployment` spec），沒有 staging 環境
- 測試用 `CACHE_STORE=array`（`phpunit.xml` force），array store 預設**不序列化**，所以「快取存物件」的問題在現有測試裡永遠不會出現
- 快取用 Redis connection `cache`（`REDIS_CACHE_DB=1`），session 用 `default`（DB 0），兩者分開
- 測試基準：上一次記錄是 257 passed（含 GD 的容器）；本機 laragon PHP 缺 GD，`CourseImageTest` 必須在容器內跑

## Goals / Non-Goals

**Goals:**
- 每一段升級（PHP → L12 → L13）都能單獨驗證：全部測試通過、通過數不減少
- 讓「快取存物件」這類問題可以被測試抓到，而不是只靠升級後人工測試

**Non-Goals:**
- 不把 Swagger docblock 遷移成 attribute（1,459 處；swagger-php deprecation 只是警告，另開 change）
- 不做分析文件第六節的其他建議項目（固定 Composer 版本、合併 CI、Larastan、移除 ignition 等）
- 不把骨架改成 L12／L13 的新預設結構，也不重新發布 config 檔；只在升級工具或錯誤訊息要求時調整

## Decisions

### D1. 一個實作分支、一個 PR，分段 commit

PHP、L12、L13 各自至少一個 commit，每個 commit 都要讓 `php artisan test` 全綠才往下一段。
- **替代方案**：三個 PR 各自 merge。缺點：master 會自動部署，等於在正式環境多跑一次 L12 的中間版本，部署與回滾風險都變兩倍，而 L12 本身也不是目標版本。
- 分段 commit 的好處：若 L13 卡住，可以 `git bisect` 或回到 L12 commit 分析，不用整包重來。

### D2. 用會序列化的 array store 測快取行為

在相關 Feature 測試裡把 `cache.stores.array.serialize` 設成 `true`，讓測試走跟 Redis 一樣的 serialize／unserialize 路徑。
- **替代方案**：測試改用 Redis。缺點：CI 沒有 Redis service，而且 `phpunit.xml` 是刻意固定 array 的。
- **待實作時驗證（不影響 spec 與 tasks）**：L13 的 `serializable_classes` 是否作用在 array store 上。驗證方法：在 L13 階段**先**寫好測試、**還沒**修 Controller 時跑一次，必須看到失敗（紅燈）。此時 `config/cache.php` 已經依 D3 明確設成 `false`。紅燈的原因要是「反序列化後不是預期的陣列」（快取型別斷言或還原失敗），不能只是被 distribution 的 merge bug 擋下來。沒有看到序列化造成的紅燈時，代表 array store 不受這個設定影響，改在該測試內暫時切到 `file` store。必須先看到紅燈才算測試有效。
- 序列化測試只放在兩個快取端點的測試中，不改全域 `phpunit.xml`，避免影響其他測試的行為。

### D3. 快取改存陣列，而不是開白名單

閉包回傳 `->all()`（課程列表的 `items`）與純陣列（評價分布），不在 `config/cache.php` 加 `serializable_classes` 白名單。
- `config/cache.php` 是 L11 留下來的，沒有 `serializable_classes`。L13 新版骨架雖然設成 `false`，但升級框架不會改既有的設定檔，缺少這個 key 時框架不一定會套用限制（我無法從本機的 L11 vendor 查證，所以不依賴預設值）。因此**明確加上** `'serializable_classes' => false`，並用測試斷言 `config('cache.serializable_classes') === false`，避免之後有人刪掉或改成白名單時沒人發現。
- **理由**：白名單等於放寬 L13 為了防止反序列化攻擊而加的預設值；改存陣列不放寬任何安全設定，改動也只有兩行。
- 評價分布順便把 `merge()` 改成 `replace()`，修正數字鍵被重新編號的 bug（使用者決定一起修，見 proposal）。

### D4. 執行環境一致性用 Unit 測試檢查

新增 `tests/Unit/RuntimePlatformTest.php`：讀 `composer.json`、`Dockerfile`、兩份 CI workflow，抽出 PHP 主次版本後互相比對，並檢查 `PHP_VERSION_ID >= 80400`。
- **理由**：三處版本不同步正是這次要修的問題；只寫在文件裡不會被執行，測試會在任何一處漂移時直接失敗。
- **替代方案**：CI 加 shell 檢查。缺點：要在兩份 CI 各寫一次，本機也跑不到。
- 失敗訊息要指出是哪個檔案（spec 要求）。

### D5. 升級時 `composer.lock` 只跟著 PHP 8.4 解析，不設 `config.platform`

不在 `composer.json` 設 `config.platform.php`。正式 image 與 CI 都是 8.4 後，lock 本身就會依 8.4 解析；額外設 platform 會在兩處宣告版本，又多一個可能漂移的地方。

## 安全確認

- **輸入驗證**：沒有新增或修改外部輸入，既有 `$request->validate()` 與 query 參數處理不變
- **資料庫存取**：兩處快取閉包內的查詢不變（Eloquent／Query Builder；評價分布既有的 `selectRaw('rating, COUNT(*) as cnt')` 沒有拼接使用者輸入，維持原樣）。沒有新增查詢，也沒有 N+1 變化
- **權限**：沒有新增或修改路由；`GET /api/diving-offers`、`GET /api/diving-offers/{id}/reviews` 仍然是公開端點，`visibleToPublic` 範圍不變
- **反序列化**：在 `config/cache.php` 明確設定 `serializable_classes = false`，並有測試鎖住（D3），不開白名單，降低快取被汙染時的物件注入風險
- **相依套件**：`composer update -W` 之後要看 `composer audit` 的結果，有已知漏洞要回報

## Risks / Trade-offs

- [正式環境 Redis 裡殘留舊的 Collection 快取，L13 讀到會還原失敗（變成 `__PHP_Incomplete_Class`）；從 deploy.yml `up -d` 到人工清快取之間，`GET /api/diving-offers` 與 `/{id}/reviews` 可能回 500] → 部署完成後第一步就做**針對性清除**（見 Migration Plan 第 3 步），只清這兩種快取。不用 `cache:clear`，因為登入失敗計數與帳號鎖定也存在同一個 cache store，全部清掉會讓被鎖的帳號提早解鎖。在低流量時段 merge，並把這段窗口寫進 PR 描述。TTL 最長 10 分鐘，就算漏清也會自己過期。
  - **替代方案**：在 deploy.yml 加清快取的步驟。缺點：之後每次部署都會清，而且只有這次需要，不值得永久改部署流程。
- [部署時 Redis queue 裡還有 L11 序列化的 job，交給 L13 worker 處理] → merge 前確認 queue 沒有積壓，部署後檢查 `failed_jobs` 沒有新增。
- [`composer update -W` 連帶升級 sanctum／reverb／socialite／sentry 等套件，行為悄悄改變] → 每段升級後跑完整測試；Reverb、OAuth、Sentry 在測試中覆蓋不足，所以放在最後的人工驗證清單裡。
- [PHPUnit 12 不再讀 `@dataProvider` docblock，那兩個測試會變成沒有參數或被跳過，但不一定會報錯] → L12 階段（PHPUnit 11）就改成 attribute，並比對改動前後的測試通過數與 assertion 數，必須相同或增加。
- [l5-swagger 跨兩個 major 版本，產生的 `api-docs.json` 可能不一樣] → 升級前後各 generate 一次並 diff；只接受排序、格式這類不影響語意的差異，其餘差異回報使用者決定。
  - **實作時發現**：l5-swagger 11 預設 analyser 只讀 attribute，docblock 一個都掃不到，`l5-swagger:generate` 直接失敗（deploy.yml 會跑這一步）。處理方式：新增 runtime 相依 `doctrine/annotations`，並在 `AppServiceProvider` 於 `GeneratorFactory` 被取用時注入 `ReflectionAnalyser([DocBlockAnnotationFactory, AttributeAnnotationFactory])`。不寫在 `config/l5-swagger.php`，因為 config 裡有物件會讓 `config:cache` 失敗。`DocBlockAnnotationFactory` 在 swagger-php 8.0 會移除，到時候必須完成 attribute 遷移。
- [實作時發現：Gitea CI 的 Alpine php84 預設 `memory_limit=128M`，全套測試峰值在 L11 時已約 126MB，升級後在 `CourseImageTest` 的 GD 縮圖測試超過上限，PHPUnit 回報 `Premature end of PHP process`] → `phpunit.xml` 以 `<ini name="memory_limit" value="512M"/>` 對齊正式環境 `docker/php/local.ini`，所有 CI 與容器一致。
- [沒有 staging，merge 就等於上線] → merge 前在本機用 production 模式（不疊加 `compose.override.yml`）`docker compose build && up -d`，執行 deploy.yml 裡的 migrate／config:cache／route:cache／view:cache／event:cache；回滾準備見下方。
- [本機 laragon 是 PHP 8.2.28，升級後本機無法直接執行 `composer`／`php artisan`（包含 IDE 和 hook 呼叫的 pint）] → 本次實作一律在容器內執行；laragon 要不要改裝 PHP 8.4 由使用者決定，不在這次範圍內，但要寫進 PR 描述提醒
- [SQLite 測試無法驗證行鎖] → 這次沒有改到鎖的程式，但 MySQL 驅動跟著框架升級，所以人工驗證要包含一次真實預約流程。

## Migration Plan

1. **merge 前（由使用者在 VPS 上做）**：把目前的 image 加上 tag `cfdive-platform:php82-l11`（web image 也一樣）、`mysqldump` 備份資料庫、確認 queue 沒有積壓
2. 在低流量時段 merge PR → deploy.yml 自動 build 並部署
3. 部署完成後立刻做針對性清除：`docker compose exec app php artisan tinker --execute="Cache::tags(['diving_offers'])->flush(); App\Models\DivingOffer::pluck('id')->each(fn (\$id) => Cache::forget(\"offer_review_distribution_{\$id}\"));"`。實作時要先在本機 production 模式驗證這個指令可以執行（tasks 6.1）
4. 照 tasks 最後一組做人工驗證，包含檢查 `failed_jobs`
5. **回滾**：本次沒有 migration，回滾就是把 compose 改用 `php82-l11` tag（或 checkout 上一個 master commit 後重新 build）再 `docker compose up -d`。L13 寫入的是純陣列，L11 讀得懂，所以回滾後不需要清快取

## Open Questions

- L13 的 `serializable_classes` 限制是否作用在 array store 上：實作時以 D2 的紅燈測試確認，結果只影響測試要用 array 還是 file store，不影響做法。
