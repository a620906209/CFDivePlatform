# 公開列表端點輸入防護：待辦

> 發現日期：2026-12-21
> 來源：`upgrade-php84-laravel13` 實作後對 `DivingOfferController::index`、`ReviewController::publicList` 執行 `hardener` 時發現。
> 性質：**升級前就存在的問題**，不是這次升級造成的。依「只改必要的地方」原則，沒有在升級分支內修正。
> 驗證程度：P1 已讀 Laravel 13.48.0 原始碼確認機制（`Query\Builder::limit()`）；P2、P3 是程式碼閱讀判斷，**尚未實際重現**。
> 實作原則：涉及行為變更，先走 OpenSpec（`/opsx:propose`），AC 對應測試後再實作。

---

## 總覽

| # | 優先 | 項目 | 影響端點 | 建議 change 名稱 |
|---|------|------|----------|------------------|
| P1 | ✅ 已完成 | `per_page` 傳負數時會一次回傳全部資料 | `GET /api/diving-offers`、`GET /api/diving-offers/{id}/reviews` | `validate-public-listing-input`（P1–P3 合併） |
| P2 | ✅ 已完成 | 課程列表的快取 key 由所有 query 參數組成，可被灌爆 | `GET /api/diving-offers` | 同上 |
| P3 | ✅ 驗證已完成；LIKE 跳脫不做 | `q`／`region`／`tag` 沒有驗證型別與長度，LIKE 萬用字元未跳脫 | `GET /api/diving-offers` | 同上 |

三項都在同兩個公開端點（不需登入），建議合併成一個 change，一次補上 `$request->validate()`。

---

## P1｜`per_page` 沒有下限（已完成：`validate-public-listing-input`，`per_page` 截斷到 1–50）

- **位置**：`app/Http/Controllers/API/DivingOfferController.php` `index()`：`min((int) $request->query('per_page', 12), 50)`；`ReviewController.php` `publicList()`：`min((int) $request->query('per_page', 20), 50)`
- **問題**：只限制上限 50，沒有下限。`?per_page=-1` 會得到 `-1`
  - Laravel 13 `Query\Builder::limit()` 只在 `$value >= 0` 時才設定 LIMIT，負數會被忽略 → 查詢沒有 LIMIT，回傳全部公開課程或該課程全部評價
  - `per_page=0` 會被 `paginate()` 改用 Model 預設值（15），不會出錯，但與文件描述不一致
- **風險**：繞過分頁，資料量大時造成高負載；課程列表的結果還會被快取 180 秒
- **建議修法**：`'per_page' => 'nullable|integer|min:1|max:50'`
- **測試**：`per_page=-1`、`0`、`51`、非數字 → 422（或沿用既有慣例改成夾在範圍內，由 spec 決定）；`per_page=50` 正常

## P2｜課程列表快取 key 由全部參數組成（已完成：key 只由正規化後的 `q`／`region`／`tag`／`per_page`／`page` 組成）

- **位置**：`DivingOfferController::index()`：`'diving_offers_'.md5(serialize($request->all()))`
- **問題**：任何額外或無意義的參數（例如 `?x=1`、`?x=2`…）都會產生一筆新的快取，每次都會打到資料庫
- **風險**：可被用來大量寫入 Redis，並讓快取完全失效；快取存放在與帳號鎖定相同的 cache store
- **建議修法**：只用驗證後、正規化的參數組 key（`q`、`region`、`tag`、`per_page`、`page`），參數缺省時填預設值再組 key
- **測試**：帶入無關參數時，與不帶時命中同一筆快取（第二次請求不查 `diving_offers`）
- **注意**：`tests/Feature/DivingOfferCacheTest.php` 的 `listCacheKey()` 依賴目前的 key 格式，修改時要一起更新

## P3｜搜尋參數沒有型別與長度驗證（驗證已完成；LIKE 跳脫不做，理由見 `validate-public-listing-input` design 的 Non-Goals：query builder 不支援 ESCAPE、需 raw SQL，且 SQLite 測試驗證不了 MySQL 行為）

- **位置**：`DivingOfferController::index()` 的 `q`、`region`、`tag`
- **問題**：
  - 傳陣列（`?q[]=x`）時，型別不符可能造成 500（**未重現**）
  - 沒有長度上限
  - `%`、`_` 沒有跳脫，使用者輸入 `%` 會變成萬用字元查詢（走參數綁定，**不是 SQL injection**）
- **建議修法**：`'q' => 'nullable|string|max:100'`，`region`、`tag` 同理；LIKE 前跳脫 `%`、`_`、`\`
- **測試**：陣列參數 → 422；超長字串 → 422；`q=%` 只匹配字面上含 `%` 的課程

---

## 後續項目

### F1｜公開端點 rate limit

- 快取 key 膨脹向量仍存在：不同 `q`／`page` 仍會產生新 key，只有 rate limit 才能真正限制
- `trustProxies(at: ['*'])` 下需先確認 IP 來源（`X-Forwarded-For`），才能依 IP 限流
- 確認正式環境 Redis 的 `maxmemory` 與 eviction policy，避免波及共用的帳號鎖定與 session

### F2｜評價列表 `sort` 的 Swagger 描述錯誤

- `app/Docs/PublicApiDoc.php` 寫 `newest / helpful`、預設 `newest`；實作是 `helpful / rating / newest`、預設 `helpful`

---

## 相關

- 升級規劃：`openspec/changes/upgrade-php84-laravel13/`
- 既有專案待辦：《2026-10-14-project-review-todo.md》
