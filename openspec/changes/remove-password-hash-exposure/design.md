# Design

## Context

`AuthController::checkUser()`（`checkMember()`／`checkProvider()` 共用）手動組出 `$userData` 陣列，並明確放入 `'password_hash' => $targetUser->password`。因為是手動組陣列，`User::$hidden` 的隱藏設定在這裡不會生效。動機見 proposal.md 的 Why 段落。

## Goals / Non-Goals

**Goals:**
- 從回應中移除密碼雜湊，並用測試鎖住，讓日後有人加回來時測試會失敗。
- 讓 Swagger 對這兩個端點的描述與實際回應一致。

**Non-Goals:**
- 不重構 `checkUser()` 的其他寫法：controller 內重複的 admin 檢查、回應中 `profile` 放在頂層而不是 `data` 底下、裸露的 Model 序列化等。這些都屬於 M1（`refactor-auth-controller`）的範圍。
- 不移除端點，也不調整路由。

## Decisions

**D1：只刪除 `password_hash` 這一行，不改成 `$targetUser->only([...])` 或 API Resource。**
- 替代方案：改用 `UserResource`，或用 `only()` 白名單。缺點是會順帶改變 `created_at` 的格式（目前是 `Y-m-d H:i:s` 字串），擴大回歸範圍。
- 理由：遵守 Rule 3（surgical）。陣列本身已經是白名單結構，刪掉這一行就足以達成目標。

**D2：用「回應原始內容不含雜湊字串」的方式斷言，而不只是檢查鍵不存在。**
- 只寫 `assertJsonMissingPath('data.password_hash')`，擋不住日後改用別的鍵名回傳雜湊，或雜湊經由 `profile` 洩漏。
- 測試會讀出該使用者在資料庫中的 `password` 值，斷言 `$response->getContent()` 不含這個字串。這樣不論雜湊出現在哪個鍵，測試都會失敗。

**D3：新增獨立的測試檔 `tests/Feature/AdminCheckUserTest.php`，不併入 `AdminEndpointAuthTest`。**
- `AdminEndpointAuthTest` 的端點清單只檢查狀態碼；這次還需要檢查回應內容與 404 情境，放在獨立檔案比較清楚。為了避免重複，跨角色的部分只針對這兩個端點撰寫。

## 安全確認

- **輸入驗證**：唯一的外部輸入是路由參數 `{id}`，方法簽章型別為 `int`，路由沒有數字約束，所以非數字的 id 會觸發 TypeError 並回 500（屬於既有行為），但值不會被拼進查詢。這不在本次範圍內，留給 M1 一併處理。
- **資料庫**：使用 Eloquent（`User::where('id')->where('role')->first()`）與 `load()`，沒有 raw SQL。單筆查詢加上一次關聯載入，沒有 N+1 問題。
- **權限**：路由位於 `routes/api.php` 的 admin 群組，掛 `auth:sanctum` + `admin`（`EnsureAdmin`），controller 內另外檢查 `role === admin`。member／provider 會得到 403，未登入得到 401。這次不改路由與 middleware。
- **前端**：前端沒有呼叫這兩個端點，不涉及 XSS 或 Auth Header。
- **資訊洩漏**：本次修改的目的就是移除敏感欄位；`profile` 序列化會套用 Model 的 `$hidden`，member／provider profile 都沒有密碼相關欄位。

## Risks / Trade-offs

- [外部腳本依賴 `password_hash`] → repo 內沒有任何呼叫端，而且這個欄位本來就不應該被使用。在 PR 說明中註明這是 breaking 變更即可。
- [回應中仍有 email 等個資] → 這是 admin 的正當用途，不在本次範圍。

## Migration Plan

純程式碼變更，沒有 migration。合併後隨自動部署上線；回滾時 revert 這個 PR 即可。
