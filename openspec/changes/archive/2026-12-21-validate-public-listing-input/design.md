# Design

## Context

- `DivingOfferController::index` 和 `ReviewController::publicList` 都用 `min((int) $request->query('per_page', N), 50)` 處理分頁筆數。Laravel 13 的 `Query\Builder::limit()` 只在值 >= 0 時才設定 LIMIT，所以負數會讓查詢完全沒有 LIMIT
- `index` 的快取 key 是 `'diving_offers_'.md5(serialize($request->all()))`；`page` 沒有被讀取，而是由 `paginate()` 透過 `Paginator::resolveCurrentPage()` 自己從 request 取，規則是 `filter_var($page, FILTER_VALIDATE_INT) !== false && (int) $page >= 1`，否則為 1
- 兩個端點都在 `routes/api.php` 的公開區塊（第 24、27 行），沒有 auth、角色 middleware，也沒有 throttle
- 專案驗證失敗的回應有兩種寫法：`AuthController` 用 `Validator::make` 回 `{ status: false, message: '驗證失敗', errors }`；其他 Controller 用 `$request->validate()`，回 Laravel 預設的 `{ message, errors }`（沒有 `status`）
- `tests/Feature/DivingOfferCacheTest.php` 有 `countOfferQueriesWhile()` 可量測 `diving_offers` 的查詢次數；`listCacheKey()` 寫死了目前的 key 格式

## Goals / Non-Goals

**Goals:**
- `per_page`、`page` 的正規化規則在快取 key 與實際查詢使用同一個值，不會出現「key 是第 2 頁、內容是第 1 頁」
- 驗證在讀取或寫入快取之前完成

**Non-Goals:**
- **LIKE 萬用字元跳脫**：Laravel 13 的 query builder（含 `whereLike`）不支援指定 ESCAPE 字元，要跳脫只能用 `whereRaw('... LIKE ? ESCAPE ?')`，違反 CLAUDE.md 的 raw SQL 禁止規則；而 SQLite 沒有預設跳脫字元，MySQL 預設是 `\`，兩者行為不同，測試（SQLite）也驗證不了正式環境（MySQL）的行為。這個問題走參數綁定，不是 SQL injection，影響只是搜尋 `%` 時結果較寬，且已受 `per_page` 上限 50 限制
- **公開端點 rate limit**：需要決定全站公開端點的限流策略，範圍超出本 change
- 評價列表 `sort` 參數的 Swagger 描述（目前寫 `newest/helpful`、預設 `newest`，實作是 `helpful/rating/newest`、預設 `helpful`）
- 不改評價列表 `sort` 的行為（未知值維持回到預設排序）
- 不改 `q`／`region`／`tag` 為 `"0"` 時被當成未篩選的既有行為（`if ($q = ...)` 的 falsy 判斷）；搜尋 `0` 沒有實際用途，改動只會增加測試面

## Decisions

### D1：`per_page` 截斷而不是回 422

使用者決定（2026-12-21）。`review-lifecycle` 既有規格已規定 `per_page=200` 要截斷成 50、不回錯誤，這次補上下限與非整數的處理，兩個端點規則一致。

- 替代方案：`min:1|max:50` 回 422。會改掉既有規格行為，也讓分頁參數錯誤直接讓前端頁面失敗，不採用

### D2：分頁正規化抽成一個小類別，兩個 Controller 共用

新增 `app/Http/Pagination/PageQuery.php`：

```php
final class PageQuery
{
    public const MAX_PER_PAGE = 50;

    public static function resolvePerPage(mixed $value, int $default): int
    public static function resolvePage(mixed $value): int
}
```

- `resolvePerPage`：`filter_var($value, FILTER_VALIDATE_INT)` 失敗（含 null、陣列、`abc`、`5.5`）回 `$default`；成功則夾在 1–`MAX_PER_PAGE`
- `resolvePage`：與 `Paginator::resolveCurrentPage()` 相同規則，失敗或小於 1 回 1
- `index` 呼叫 `paginate($perPage, ['*'], 'page', $page)`，明確傳入正規化後的頁碼，確保 key 與查詢使用同一個值
- 替代方案：兩個 Controller 各寫一份私有方法。邏輯完全相同且有邊界規則，重複兩份容易再度不一致，不採用
- 替代方案：`$request->validate()` 搭配 `integer|min:1|max:50` 再 `min/max`。驗證失敗會回 422，與 D1 衝突

### D3：`q`／`region`／`tag` 用 `Validator::make` 驗證，回 `{ status: false, ... }`

```php
$validator = Validator::make($request->query(), [
    'q' => 'nullable|string|max:100',
    'region' => 'nullable|string|max:100',
    'tag' => 'nullable|string|max:100',
]);
```

- 失敗回 422 `{ status: false, message: '驗證失敗', errors }`，符合 CLAUDE.md 的 API 失敗格式，與 `AuthController` 一致
- 只驗證 `$request->query()`；這是 GET 端點，不讀 body
- 驗證放在方法最前面，早於 `Cache::tags(...)->remember()`，失敗時不查詢、不寫快取
- 空字串由全域的 `ConvertEmptyStringsToNull` 轉成 null，`nullable` 可通過，與現行「空字串視為未篩選」一致
- 替代方案：`$request->validate()`。回應少了 `status` 欄位，不符合專案 API 失敗格式，不採用
- 100 字元上限：課程 `title`、`location`、`spot`、`region`、`tag` 都是一般字串欄位，搜尋字串超過 100 字元沒有實際用途

### D4：快取 key 只由正規化參數組成

```php
$cacheKey = 'diving_offers_'.md5(serialize([
    'q' => $validated['q'] ?? null,
    'region' => $validated['region'] ?? null,
    'tag' => $validated['tag'] ?? null,
    'per_page' => $perPage,
    'page' => $page,
]));
```

- 查詢條件也改讀 `$validated`，不再讀 `$request->query()`，確保 key 與查詢使用同一份值
- 保留 `diving_offers_` 前綴與 `diving_offers` tag，Provider／Admin 異動時的 `flush()` 不受影響
- 新 key 與舊 key 的 hash 一定不同，舊快取 TTL 180 秒後自然過期
- 測試的 `listCacheKey()` 改成用相同的正規化陣列計算無參數時的 key

## 安全確認

- **輸入驗證**：`q`、`region`、`tag` 在 Controller 方法開頭以 `Validator::make` 驗證；`per_page`、`page` 以 `PageQuery` 正規化（D1、D2）。不拼接進 SQL 或 shell，查詢一律走 Eloquent 參數綁定
- **資料庫存取**：Eloquent／Query Builder，不新增 raw SQL；`publicList` 既有的 `selectRaw('rating, COUNT(*) as cnt')` 不在本次修改範圍。N+1：`index` 不載入關聯；`publicList` 已 `with('votes')`，不變
- **權限**：兩個端點維持公開（member、provider、admin、未登入的行為相同），不新增路由、不改 middleware。`index` 只回 `visibleToPublic()` 的課程；`publicList` 以 `DivingOffer::visibleToPublic()->findOrFail()` 擋未公開課程，不變
- **快取濫用**：本次只擋「加無關參數」與「分頁參數變形」產生的新 key；變換 `q` 內容仍會產生新 key，需要 rate limit 才能真正限制（見 Risks）
- **前端**：不改前端；回應不新增直接渲染的欄位

## Risks / Trade-offs

- [變換 `q` 仍可產生大量快取 key] → 長度上限 100 縮小單筆大小；真正限制需要公開端點 throttle，列為後續待辦（更新 `docs/analysis/2026-12-21-public-listing-input-hardening-todo.md`）
- [前端搜尋框輸入超過 100 字元時收到 422] → `CoursesView.vue` 既有 catch 會顯示「無法載入課程」，不會白畫面；是否在前端加 `maxlength` 留待之後的前端 change
- [`per_page=-1` 從「回傳全部」變成「每頁 1 筆」] → 是修正而非回歸；目前前端固定送 12，不受影響
- [SQLite 測試] → 本 change 不涉及行鎖，SQLite 足以驗證所有 scenario

## Migration Plan

1. 正常 PR → merge → 自動部署，不需 migration
2. 部署後舊格式的快取 key 不再被讀取，180 秒內自然過期，不需手動清除
3. 回滾：revert PR 即可，無資料變更
