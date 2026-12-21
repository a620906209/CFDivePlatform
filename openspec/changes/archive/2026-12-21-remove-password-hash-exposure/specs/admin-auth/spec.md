## MODIFIED Requirements

### Requirement: 管理員查詢指定用戶資料
後端 SHALL 提供 `GET /api/admin/check-member/{id}` 與 `GET /api/admin/check-provider/{id}`（需 Bearer token，role=admin），依角色查詢指定用戶的基本資料與對應 profile。成功回應的格式 SHALL 為 `{ status: true, data: { id, name, email, created_at }, profile }`。回應的任何位置都 MUST NOT 包含使用者的密碼或密碼雜湊（例如 `password`、`password_hash`）。

#### Scenario: 查詢存在的用戶
- **WHEN** 管理員以有效 id 查詢對應角色的用戶
- **THEN** 回傳 HTTP 200，`status` 為 true，`data` 含 `id`、`name`、`email`、`created_at`，`profile` 為該用戶對應角色的 profile（該用戶尚無 profile 時為 null）

#### Scenario: 回應不包含密碼雜湊
- **WHEN** 管理員以有效 id 呼叫 `GET /api/admin/check-member/{id}` 或 `GET /api/admin/check-provider/{id}`
- **THEN** 回傳 HTTP 200，回應 JSON 的 `data` 不含 `password_hash` 與 `password` 鍵，且整個回應內容不含該用戶在資料庫中的密碼雜湊字串

#### Scenario: id 不存在或角色不符
- **WHEN** 查詢的 id 不存在，或該用戶角色與端點不符（如以 check-member 查 provider）
- **THEN** 回傳 HTTP 404，`status` 為 false

#### Scenario: 非管理員角色不可查詢
- **WHEN** member 或 provider 以自己的有效 token 呼叫 `GET /api/admin/check-member/{id}` 或 `GET /api/admin/check-provider/{id}`
- **THEN** 回傳 HTTP 403，`status` 為 false，回應不含任何用戶資料

#### Scenario: 未登入不可查詢
- **WHEN** 未帶 token 呼叫 `GET /api/admin/check-member/{id}` 或 `GET /api/admin/check-provider/{id}`
- **THEN** 回傳 HTTP 401
