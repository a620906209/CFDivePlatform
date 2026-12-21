# CLAUDE.MD

## 語言設定

所有回應、說明、註解一律使用**繁體中文**。
程式碼內的變數名稱、函式名稱維持英文。

---

## 專案概況

- **後端**：PHP 8.4 / Laravel 13（Sanctum、Reverb、Socialite）
- **前端**：Vue 3（`frontend/`）
- **DB**：MySQL 8.0（Docker 容器）；測試使用 SQLite `:memory:`
- **部署**：Docker Compose + Nginx Proxy Manager，跑在自架 VPS；**push master 會觸發 Gitea Actions 自動部署**（`deploy.yml`）

### 工具分工

- **Claude Code**：主要的實作工具（OpenSpec 流程、寫程式、提交）。專案的 skill 與指令放在 `.claude/`
- **Pi agent**：目前用於審查（review）與環境、工具調整；不負責主要實作
- `CLAUDE.md` 是兩個工具共同讀取的規則來源；`.claude/skills/`、`.claude/commands/` 僅 Claude Code 讀取，Pi 不會載入
- 因此跨工具都必須遵守的規則一律寫在本檔，不要只寫在 skill 裡

---

## 禁止行為

- 禁止直接 push 或 force push `master`（會觸發自動部署，一律走 PR）
- 禁止在未確認 spec 對應關係、或 Acceptance Criteria 未對應測試任務的情況下開始實作（見「OpenSpec 工作流規則」）
- 禁止使用 raw SQL query（除非有明確說明理由）
- 禁止在前端直接使用 `innerHTML` / `v-html` 渲染未經處理的使用者輸入
- 禁止在未檢查呼叫者角色的情況下新增 member / provider 路由（見「授權規範」）
- 禁止修改已合併的 migration（見「Laravel 規則」）
- 禁止在輸出或 commit 中顯示 remote URL（`git remote -v` 的輸出可能含有憑證）

---

## 驗證指令

本機沒有可用的 PHP 8.4，**不在本機跑 PHP 指令**；一律使用容器（image `cfdive-test-gd`，vendor 在 named volume `cfdive-vendor`）：

```bash
MSYS_NO_PATHCONV=1 docker run --rm --entrypoint "" \
  -v "C:/laragon/www/CFDivePlatform:/var/www" -v cfdive-vendor:/var/www/vendor \
  -w /var/www cfdive-test-gd php artisan test
```

- 測試：上面的指令；可加 `--filter=<TestName>`
- 格式：同一個容器執行 `./vendor/bin/pint --test <檔案>`。以**整個檔案**為單位，只跑本次改到的檔案；格式化造成的變動另開 `style:` commit，不和功能變更混在一起
- 靜態分析：同一個容器執行 `./vendor/bin/phpstan analyse --memory-limit=1G`（Larastan，level 8，設定在 `phpstan.neon`；CI 也會跑，失敗就擋 PR）
  - level 8 會擋「對可能為 null 的值存取屬性或呼叫方法」：`Model::find()`、`first()` 的結果要先檢查；`$request->user()` 即使路由掛了 `auth:sanctum` 也會被視為可能 null，寫成 `$user = $request->user(); abort_if($user === null, 401);` 再使用
  - 既有錯誤記錄在 `phpstan-baseline.neon`；**禁止為了讓新錯誤通過而重新產生 baseline 或加 ignore**，新程式碼必須自己修到通過
  - 修掉既有錯誤後，PHPStan 會回報 baseline 有對不上的項目；此時才用 `--generate-baseline` 重新產生，並確認 diff 只有減少
- 前端：改到 `frontend/` 時執行 `npm --prefix frontend run lint` 與 `npm --prefix frontend run build`（本機 Node 即可）。ESLint 只開正確性規則（`eslint-plugin-vue` essential），`vue/no-v-html` 為 error；不要為了通過而加 `eslint-disable`
- 相依套件：CI 會跑 `composer audit` 與 `npm audit --audit-level=high`，有已知漏洞就擋 PR
  - **推送前**先在本機跑一次：同一個容器執行 `composer audit --abandoned=ignore`；前端執行 `npm --prefix frontend audit --audit-level=high`
  - 漏洞公告隨時會發布，本機通過不保證 CI 通過，也可能在合併後讓 master 的 CI 變紅；這不是該 PR 的錯，另開 `fix/` 分支升級套件即可
  - 修法：先試 `npm audit fix`（不加 `--force`）或 `composer update <套件>`（只升級該套件），並確認 build、測試與 phpstan 通過
- OpenSpec：`openspec validate --specs --strict`、`openspec status --change <name>`
- 測試的限制：SQLite 不能驗證 `lockForUpdate` 等行鎖行為，JSON 函式、外鍵約束、enum、collation（大小寫、排序）的行為也與 MySQL 不同；涉及這些的變更不可只憑測試通過就宣稱正確，需註明並另外人工確認
- 完成 task 後的回報格式見 `.claude/skills/verify-and-report/SKILL.md`

---

## Git 與 PR 流程

- 遠端：`vps`（自架 Gitea，PR 與部署）為主；`origin`（GitHub）為鏡像，非必要不需推送
- 分支前綴：`feat/`、`fix/`、`chore/`、`docs/`、`security/`、`test/`、`perf/`；kebab-case 英文
- Commit：`type(scope): 繁體中文描述`，type 同分支前綴（另有 `ci`、`refactor`、`style`）
- 使用者會在背景合併 PR 並切回 master；**每次 commit 前先確認目前分支**
- OpenSpec 變更的 PR 切分依規模決定：
  - **預設**：規劃、實作、歸檔放在同一個 PR，但必須是分開的 commit（規劃 → 實作 → style → 歸檔），方便逐段審查
  - **規劃獨立成一個 PR**（先確認規格再實作），符合任一條件時：migration／資料結構變更、改變認證授權模型、涉及部署／Docker／CI、同時修改 3 個以上 capability、spec-reviewer 或 design-hardener 回 FAIL 需要討論
  - **歸檔獨立成一個 PR**：tasks 含 merge 後才能做的正式環境驗證時，等驗證完成再歸檔
  - 不確定屬於哪一種時，先問使用者
- 功能分支推送到 `vps` 後由使用者在 Gitea 開 PR 並合併；合併後再 `git checkout master && git pull vps master`，並刪除本機分支

---

## OpenSpec 工作流規則

專案背景與 artifact 撰寫規則以 `openspec/config.yaml` 為準，本檔不重複維護。

### Task 執行前

1. 這個 task 對應哪一條 spec？（必須能指向具體文件與段落）
2. Acceptance Criteria 是否已定義且可測量？每一條是否已對應至少一項測試任務（單元測試或 Feature 測試）？未對應者禁止進入實作階段
3. 這個 task 完成後，哪些 spec 文件需要同步更新？

### Task 執行後

主動告知（格式見 `verify-and-report` skill）：

- 實作結果是否與 spec 描述一致；有偏差時列出並詢問是否更新 spec
- spec 同步狀態：有沒有影響現有 spec 描述的行為？需要更新哪個文件？
- 測試是否涵蓋本次的 Acceptance Criteria；未涵蓋者說明原因
- 維護性提醒（非阻擋）：是否有應抽共用的重複邏輯、命名是否與現有規範一致

---

## 審查流程（subagent）

審查角色有兩套定義，內容相同，分別給兩個工具載入；兩者都是**唯讀**（只讀取與執行白名單內的驗證命令，不修改檔案、不 commit、不 push）：

- **Pi agent**（`.pi/agents/`，`github-copilot/gpt-5.6-terra`）：與實作端的 Claude 屬不同模型家族，跨家族審查，**優先使用**
- **Claude Code**（`.claude/agents/`，`sonnet`）：同家族、只是 context 隔離，適合快速自檢
- 兩套需保持同步：修改其中一套時，必須同步更新另一套（差異僅有 frontmatter 的 `tools`、`model`，以及工具名稱的寫法）

| 時機 | 角色 | 用途 |
|------|------|------|
| OpenSpec 文件寫完、**實作之前** | `spec-reviewer` | 需求完整性、安全與權限、AC 與測試任務的雙向對應、與既有規格一致性 |
| `spec-reviewer` 通過後、實作之前，且符合觸發條件 | `design-hardener` | 安全原語、Docker 與部署 runtime、Composer／npm 相依、migration 與自動部署、失效模式（不符合觸發條件可略過） |
| Controller／Service 變更**全部完成、確定不會再改**之後 | `hardener`（Claude Code skill，Pi 不會載入） | 補強參數驗證、資源存在性與擁有權、狀態機、併發、例外邊界、日誌；只補缺漏，不重寫正確的程式碼 |
| 程式碼變更**全部完成**、提 PR 之前 | `strict-reviewer` | 分層、Eloquent、安全與授權、測試與專案慣例 |

- 套用 `hardener` 後若又修改了程式碼，改完再呼叫 `strict-reviewer`；沒有修改則不需重複呼叫
- 結果為 `FAIL` 或 `BLOCKED` 時，必須先修正或解除限制再重新審查，不可直接進入下一階段
- `strict-reviewer` 在本機跑不了測試會回 `BLOCKED`：改用容器執行測試與 pint，並把結果交給審查者
- 審查結果是參考意見，不取代使用者判斷；審查者與實作者意見不同時，由使用者決定

---

## 授權規範

- `routes/api.php` 的 `member`、`provider`、`admin` 路由群組分別掛 `auth:sanctum` + `member`／`provider`／`admin` 角色 middleware（`EnsureMember`／`EnsureProvider`／`EnsureAdmin`，規格見 `openspec/specs/role-authorization/`）
- 所有掛 `auth:sanctum` 的路由（含沒有角色 middleware 的共用路由、`Broadcast::routes`）都必須同時掛 `active`（`EnsureActiveUser`，規格見 `openspec/specs/account-deactivation/`），順序為 `auth:sanctum` → `active` → 角色；漏掛會讓已停用帳號繼續使用該路由
- 新路由必須掛對應角色 middleware，並保留 Controller 內的資源所有權檢查（middleware 只擋跨角色，不擋同角色存取他人資源）
- member + provider 共用的路由（通知、即時訊息）沒有角色 middleware，Controller 必須自行檢查資源所有權；admin 能否存取這類路由尚未定案
- 每個涉及權限的路由都必須有跨角色測試（member / provider / admin / 未登入各自的預期結果，參考 `tests/Feature/AdminEndpointAuthTest.php`）

---

## 安全確認問題

**觸發條件**：task 涉及以下任一項時，實作前必須先回答下列問題，未回答完畢不得開始實作：

- 新增或修改 API 端點（含其接受的參數）
- 改變認證或授權邏輯
- 檔案上傳或處理
- 呼叫外部 API / Webhook

**問題**

- **輸入驗證**：外部輸入在哪一層驗證？有沒有直接拼接進 SQL 或 shell 指令？
- **資料庫**：是否使用 Eloquent / Query Builder？多表寫入是否在 transaction 內？（N+1 由 `preventLazyLoading` 在非正式環境直接拋例外；列表類的測試至少建立 2 筆資料才觸發得到）
- **權限**：需要什麼權限？檢查在哪一層？有沒有可能被未授權使用者觸發？
- **前端**：有沒有直接將使用者輸入渲染進 DOM？API 呼叫有沒有帶正確的 Auth Header？
- **輸出**：回應或 log 是否可能帶出密碼、雜湊、token 等機敏資料？

### 機敏資訊管理

- 密碼、API Key 等一律放 `.env`，不進版本控制；設定檔使用 `${VAR}` 引用環境變數
- 不讀取、不輸出 `.env` 的實際值（`.env.example` 可以讀）

---

## Laravel 規則

- **`env()`**：只能在 `config/*.php` 呼叫，其他地方一律用 `config()`（`config:cache` 之後 `env()` 會回傳 null，只有正式環境會壞）
- **Mass Assignment**：Model 必須設定 `$fillable`，禁止 `$guarded = []`
- **Migration**：見下方「Migration 與自動部署」
- **Transaction**：一次寫入多張表時用 `DB::transaction()`；需要防止併發超賣時再加 `lockForUpdate`
- **分層**：新增業務邏輯優先抽成 `app/Services/`；新端點的驗證放 `app/Http/Requests/` 的 FormRequest，不要再擴大 Controller（目前兩個目錄都還沒有；既有 `AuthController` 的重構見 `docs/analysis/2026-10-14-project-review-todo.md` M1）
- **日誌**：禁止把 token、密碼、雜湊、完整 request body 寫進 log
- **API 回應格式**：成功 `{ status: true, message?, data }`；失敗 `{ status: false, message, errors? }`
- **位置**：Controller 位於 `app/Http/Controllers/API/`；路由集中於 `routes/api.php`；Swagger 註解集中於 `app/Docs/`，新增或修改端點時同步更新

### Migration 與自動部署

`deploy.yml` 的順序是 `docker compose up -d`（新程式碼開始服務）→ 等 app healthy → `php artisan migrate --force`。因此：**新程式碼會先在舊 schema 上跑一段時間**（app、queue-worker、scheduler 都是）；部署前**沒有自動備份**、沒有 maintenance mode；migrate 失敗時部署中止，但新程式碼已經上線，也**不會自動 rollback**（`down()` 不會被執行）。

- **已合併的 migration 不可修改**，只能新增；正式環境已執行過的檔案改了也不會重跑
- **每個 migration 必須同時相容新舊程式碼**（先擴充、後收斂）：
  - 新增欄位：設為 nullable 或給 default；在既有資料表加 `NOT NULL` 欄位必須有 default
  - 新程式碼在 migration 完成前就會執行，讀寫新欄位／新資料表的路徑不能讓整個請求失敗；做不到時，先單獨部署 migration，再部署使用它的程式碼
  - 刪除欄位或資料表：分兩次部署——第一次移除所有使用處，第二次才刪
  - 改名欄位、改型別或縮小長度（**enum 增減值也算**，MySQL 會執行 `ALTER TABLE`）：視同「新增 + 搬資料 + 切換 + 刪除」，至少分兩次部署；不要用 `renameColumn` 一次完成
- **一個 migration 只做一件 schema 變更**：MySQL 的 DDL 會隱式 commit，不能包在 transaction 裡回滾；一個檔案做多件事，中途失敗會留下做一半的 schema，需要人工修復
- **資料搬移必須可重跑**（idempotent）：失敗後重新部署要能從中途繼續，不會重複寫入或覆蓋
- **破壞性 migration**（刪除、改名、改型別、會更新既有資料）：PR 描述必須標明，並在 merge 前由使用者在 VPS 手動備份（`mysqldump`）；不確定是否破壞性時，視為破壞性
- **驗證**：測試用 SQLite，不能證明 migration 在 MySQL 上可行（enum、改欄位、外鍵、索引長度行為都不同）。含 migration 的變更，提 PR 前必須執行：
  ```bash
  bash docker/check-migrations.sh [N] --seed   # N = 本次新增的 migration 數量，預設 1
  ```
  腳本會建立一次性的 MySQL 8.0 容器（tmpfs，結束即刪），不讀 `.env` 的 DB 設定，也不會連到開發或正式資料庫。**不要自行組指令連其他資料庫**。`--seed` 會先退回本次變更之前的 schema、以 `DemoSeeder` 塞入資料，再執行新的 migration；只有 DemoSeeder 依賴本次新 schema 而無法執行時，才改用不加 `--seed` 的空資料庫模式，並在回報中註明
- **demo 資料通過不代表正式資料能通過**：以下變更在 PR 描述中必須說明風險，並附上讓使用者在 VPS 執行的唯讀預檢 SQL（例如查重複值、超長值、孤兒列的 `SELECT`），預檢結果確認為 0 才 merge：
  - 在既有資料表加 unique 索引
  - 縮小欄位長度、改型別或 enum 減值（既有資料可能被截斷，或在 strict mode 直接報錯）
  - 新增外鍵或把欄位改成 `NOT NULL`
- `down()` 只用於本機回滾與上面的驗證；正式環境部署**永遠不會執行** `down()`，不能把它當成上線失敗時的安全網
- 含 migration 的 change，規劃必須獨立成一個 PR（見「Git 與 PR 流程」），且需經過 `design-hardener`

### Queue 與自動部署

部署前已排入佇列的任務，會在部署後由新程式碼反序列化執行。目前進佇列的是 `ShouldQueue` 的 Notification（`app/Notifications/`）；`app/Events/` 的廣播事件都是 `ShouldBroadcastNow`（同步送出、不進佇列），若改成 `ShouldBroadcast` 就同樣適用以下規則：

- 已上線的 queued 類別（Job、Notification、Listener、Mailable）禁止改名或搬 namespace，也不可移除或改變建構子參數、屬性的型別
- 需要變更時，新增一個類別；舊類別保留至少一次部署，確認佇列中已無舊任務再刪除
- 新增的屬性**不可使用 constructor promotion**，必須宣告為一般屬性並給預設值（舊 payload 反序列化時不會呼叫建構子，參數預設值不會生效）

---

## 程式碼風格

- 命名：function 用動詞片語（`getUserById`）；Boolean 以 `is`／`has`／`can` 開頭；不用非通用縮寫；Class 不用 `Manager`／`Helper`／`Utils` 字尾
- Function 超過 20 行或參數超過 3 個時，說明理由或主動提示拆分（參數多可考慮 DTO）
- 註解只解釋「為什麼」，不描述行為；TODO 必須帶 issue 連結或日期
- 依賴透過 Laravel DI Container 注入；優先組合（Trait）而非繼承，繼承不超過 2 層

---

## 溝通風格

- 發現問題直接說，不要繞彎
- 有不確定的地方，明確標注「我不確定，需要你確認」
- 不要重複確認已經決定的技術選擇

---

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

Rules:
- When graphify-out/graph.json exists, run `graphify query "<question>"` before your first grep, search or source-file read for a codebase question, and put this rule in every subagent prompt that explores code. Read raw files only for lines the graph or an earlier read already located. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
