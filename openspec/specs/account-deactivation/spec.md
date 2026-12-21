# account-deactivation Specification

## Purpose
定義帳號被停用（`users.is_active = false`）後的強制效果：停用者不能再使用任何需要登入的 API，即使手上仍有停用前發出的 token；停用當下撤銷其全部 token。用來讓管理員的停用處置立即且持續有效。

## Requirements

### Requirement: 停用帳號不能存取需要登入的端點
所有需要 Bearer token 的 API（member／provider／admin 路由群組，含各自的 refresh、logout 與 change-password；通知；預約即時訊息；`POST /api/reviews/{id}/helpful`；通用 `POST /api/logout`；`GET /api/user`；`POST /api/broadcasting/auth`）SHALL 在驗證 token 之後檢查使用者的 `is_active`。

- `is_active` 為 `false` 時，SHALL 回應 HTTP 403 `{ status: false, message: "帳號已被停用" }`，且不執行端點本身的動作（不發出新 token、不寫入資料）。
- 這項檢查 SHALL 先於角色檢查執行：停用者呼叫其他角色的路由時，同樣得到「帳號已被停用」。
- 未帶 token 或 token 無效時，維持既有的 HTTP 401。
- 啟用中的使用者行為不變。

#### Scenario: 停用的 member 以舊 token 存取自己的路由
- **WHEN** member 取得 token 後，`is_active` 被改為 `false`，再以該 token 呼叫 `GET /api/member/profile`
- **THEN** 回應 HTTP 403，`message` 為「帳號已被停用」

#### Scenario: 停用的 provider 以舊 token 存取自己的路由
- **WHEN** provider 取得 token 後，`is_active` 被改為 `false`，再以該 token 呼叫 `GET /api/provider/offers`
- **THEN** 回應 HTTP 403，`message` 為「帳號已被停用」

#### Scenario: 停用的 admin 以舊 token 存取自己的路由
- **WHEN** admin 取得 token 後，`is_active` 被改為 `false`，再以該 token 呼叫 `GET /api/admin/stats`
- **THEN** 回應 HTTP 403，`message` 為「帳號已被停用」

#### Scenario: 未登入存取角色路由
- **WHEN** 不帶 token 呼叫 `GET /api/member/profile`、`GET /api/provider/offers`、`GET /api/admin/stats`
- **THEN** 三者都回應 HTTP 401

#### Scenario: 停用者無法 refresh 換新 token
- **WHEN** 停用的 member、provider、admin 分別以舊 token 呼叫 `POST /api/member/refresh`、`POST /api/provider/refresh`、`POST /api/admin/refresh`
- **THEN** 三者都回應 HTTP 403，`message` 為「帳號已被停用」；該使用者的 `personal_access_tokens` 筆數不變
- **AND** 不帶 token 呼叫這三個端點時回應 HTTP 401

#### Scenario: 停用者無法使用共用路由
- **WHEN** 停用的 member 與停用的 provider，各自以舊 token 呼叫 `GET /api/notifications`、`GET /api/bookings/messages/unread-counts`，以及自己預約的 `GET /api/bookings/{booking}/messages`
- **THEN** 全部回應 HTTP 403，`message` 為「帳號已被停用」
- **AND** 不帶 token 呼叫時回應 HTTP 401

#### Scenario: 停用者無法發送即時訊息
- **WHEN** 停用的 member 以舊 token 對自己的預約呼叫 `POST /api/bookings/{booking}/messages`
- **THEN** 回應 HTTP 403，`booking_messages` 筆數不變

#### Scenario: 停用者無法取得廣播頻道授權
- **WHEN** 停用的 member、provider、admin 分別以舊 token 呼叫 `POST /api/broadcasting/auth`，頻道為自己的 `private-App.Models.User.{id}`
- **THEN** 三者都回應 HTTP 403
- **AND** 不帶 token 呼叫時回應 HTTP 401

#### Scenario: 停用者無法使用其他已登入端點
- **WHEN** 停用的 member 以舊 token 呼叫 `GET /api/user`、`POST /api/reviews/{id}/helpful`、`POST /api/logout`
- **THEN** 三者都回應 HTTP 403；`review_votes` 筆數不變

#### Scenario: 停用者呼叫其他角色的路由
- **WHEN** 停用的 provider 以舊 token 呼叫 `GET /api/member/profile`
- **THEN** 回應 HTTP 403，`message` 為「帳號已被停用」

#### Scenario: 重新啟用後恢復存取
- **WHEN** 停用的 member 被改回 `is_active = true`，再以有效 token 呼叫 `GET /api/member/profile` 與 `GET /api/notifications`
- **THEN** 兩者都回應 HTTP 200

#### Scenario: 啟用中的使用者不受影響
- **WHEN** 啟用中的 member、provider、admin 各自以有效 token 呼叫自己角色的 profile 或列表端點與 refresh 端點
- **THEN** 回應與這個變更之前相同（HTTP 200）

### Requirement: 停用效果的保證範圍
「停用帳號不能存取需要登入的端點」SHALL 適用於停用（`is_active = false` 已寫入資料庫）之後才開始的請求。停用前已通過檢查、仍在執行中的請求（例如 refresh、建立預約）SHALL NOT 被要求中途取消，可能照常完成；此類請求若產生新 token，該 token 之後的任何請求 SHALL 得到 HTTP 403「帳號已被停用」。
#### Scenario: 在途請求取得的 token 無法使用
- **WHEN** 使用者已被停用，但持有一個在停用之後才建立的 token（模擬停用前已通過檢查的 refresh 在停用後才完成），以該 token 呼叫自己角色的任一路由
- **THEN** 回應 HTTP 403，`message` 為「帳號已被停用」

### Requirement: 停用時撤銷全部 token
管理員透過 `PUT /api/admin/members/{id}/toggle-active` 或 `PUT /api/admin/providers/{id}/toggle-active` 把帳號從啟用改為停用時，系統 SHALL 刪除該使用者的全部 Sanctum token。狀態變更與撤銷 token SHALL 一起成功或一起失敗。

- 從停用改回啟用時，SHALL NOT 發出或還原任何 token；使用者需重新登入。
- 其他使用者的 token SHALL NOT 受影響。

#### Scenario: 停用會員時撤銷其 token
- **WHEN** 會員 A 有 2 個 token，管理員對 A 呼叫 toggle-active（啟用 → 停用）
- **THEN** 回應 HTTP 200 `{ status: true, message: "帳號已停用", data: { is_active: false } }`；A 的 `personal_access_tokens` 筆數為 0；其他會員的 token 筆數不變

#### Scenario: 停用教練時撤銷其 token
- **WHEN** 教練 P 有 1 個 token，管理員對 P 呼叫 toggle-active（啟用 → 停用）
- **THEN** P 的 `personal_access_tokens` 筆數為 0；以 P 的舊 token 呼叫 `GET /api/provider/offers` 回應 HTTP 401

#### Scenario: 重新啟用不發出 token
- **WHEN** 管理員對停用的會員 A 呼叫 toggle-active（停用 → 啟用）
- **THEN** 回應 HTTP 200 `{ status: true, message: "帳號已啟用", data: { is_active: true } }`；A 的 `personal_access_tokens` 筆數仍為 0；A 以正確密碼呼叫 `POST /api/member/login` 回應 HTTP 200

#### Scenario: 撤銷 token 失敗時不改變狀態
- **WHEN** 管理員停用會員 A，刪除 token 的步驟拋出例外
- **THEN** 請求失敗（HTTP 500），A 的 `is_active` 仍為 `true`，A 的 token 筆數不變
