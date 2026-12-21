# Proposal

## Why

`GET /api/admin/check-member/{id}` 與 `GET /api/admin/check-provider/{id}` 在回應的 `data.password_hash` 欄位回傳使用者的 bcrypt 密碼雜湊（資安審查 `docs/analysis/2026-12-21-security-review.md` S3）。這個欄位沒有任何業務用途，而且刻意繞過了 `User::$hidden` 對 `password` 的隱藏。

一旦 admin token 外洩（admin token 存在 localStorage，見 M4），攻擊者就能逐一列舉全站使用者的雜湊並離線破解。密碼最短只要 6 碼，破出的密碼還能拿去其他網站撞庫，所以影響會超出本平台。

## What Changes

- 兩個端點的回應移除 `data.password_hash`；其餘欄位（`data.id`、`name`、`email`、`created_at` 與頂層 `profile`）維持不變。
- 規格明確列出這兩個端點的回應欄位，並禁止回傳任何密碼或密碼雜湊。
- 修正 Swagger（`app/Docs/AdminApiDoc.php`）對這兩個端點的回應描述。原本寫的是 `{status, exists}`，與實際回應不一致；改為與實際回應相符，而且不包含 `password_hash`。
- 補上這兩個端點目前缺少的 Feature 測試（四種角色的權限測試，以及 404 情境）。
- **BREAKING（理論上）**：如果有外部呼叫端依賴 `data.password_hash`，這個欄位會消失。目前 `frontend/src` 與 `tests/` 都沒有呼叫這兩個端點，所以預期沒有實際影響。

不在本次範圍：移除這兩個端點，或將它們合併到 `/api/admin/members/{id}`、`/api/admin/providers/{id}`（已評估，決定先保留）。

## Capabilities

### New Capabilities

（無）

### Modified Capabilities

- `admin-auth`：「管理員查詢指定用戶資料」Requirement 改為明確列出回應欄位、禁止回傳密碼雜湊，並補上跨角色的預期結果。

`swagger-admin-api` 的 Requirement 只要求這兩個端點要有文件，沒有規定回應內容，因此這次只修正 Swagger 註解的內容，不需要修改該規格。

## Impact

- 程式碼：`app/Http/Controllers/API/AuthController.php` 的 `checkUser()`；`app/Docs/AdminApiDoc.php` 的 `checkMember()`／`checkProvider()` 註解。
- 測試：新增 `tests/Feature/AdminCheckUserTest.php`。
- API 回應格式：維持 `{ status, data, profile }`，只少了 `data.password_hash` 一個欄位。
- 前端行為：沒有影響（前端沒有呼叫這兩個端點）。
- 路由與 middleware：沒有改變（仍然是 `routes/api.php` 的 admin 群組，`auth:sanctum` + `admin`）。
