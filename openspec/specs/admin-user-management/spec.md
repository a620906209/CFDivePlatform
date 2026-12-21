# admin-user-management Specification

## Purpose

定義管理員查看與管理會員/教練帳號的 API：列表查詢、詳情查看、啟用停用切換；教練驗證狀態變更改由審核狀態機（見 provider-verification）管理。

## Requirements

### Requirement: 管理員查看會員列表
後端 SHALL 提供 `GET /api/admin/members`（需 Bearer token，role=admin），回傳所有 role=member 的用戶，支援關鍵字搜尋與分頁。

#### Scenario: 取得全部會員列表
- **WHEN** 管理員送出 GET 請求不帶參數
- **THEN** 回傳 HTTP 200，`{ status: true, data: [...members with memberProfile], meta: { total, per_page, current_page, last_page } }`，預設每頁 15 筆

#### Scenario: 搜尋會員
- **WHEN** 管理員送出 `?q=王小明`
- **THEN** 只回傳 name 或 email 包含「王小明」的會員

---

### Requirement: 管理員查看會員詳情
後端 SHALL 提供 `GET /api/admin/members/{id}`，回傳指定會員的完整資料。

#### Scenario: 取得存在的會員詳情
- **WHEN** 管理員送出有效 id 的 GET 請求
- **THEN** 回傳 HTTP 200，包含 user 資料與 memberProfile

#### Scenario: 會員不存在
- **WHEN** 指定 id 的用戶不存在或 role 非 member
- **THEN** 回傳 HTTP 404，`{ status: false, message: "用戶不存在" }`

---

### Requirement: 管理員啟用/停用會員帳號
後端 SHALL 提供 `PUT /api/admin/members/{id}/toggle-active`，反轉指定會員的 `is_active` 狀態。從啟用改為停用時，SHALL 同時撤銷該會員的全部 Sanctum token；停用後的效果見 `account-deactivation` 規格。

#### Scenario: 停用啟用中的帳號
- **WHEN** 管理員對 is_active=true 的會員發送請求
- **THEN** 將 is_active 設為 false，回傳 HTTP 200，`{ status: true, message: "帳號已停用", data: { is_active: false } }`；該會員的 `personal_access_tokens` 筆數為 0

#### Scenario: 啟用停用中的帳號
- **WHEN** 管理員對 is_active=false 的會員發送請求
- **THEN** 將 is_active 設為 true，回傳 HTTP 200，`{ status: true, message: "帳號已啟用", data: { is_active: true } }`；不發出新 token

### Requirement: 管理員查看教練列表
後端 SHALL 提供 `GET /api/admin/providers`（需 Bearer token，role=admin），回傳所有 role=provider 的用戶，支援搜尋與分頁，含 providerProfile。

#### Scenario: 取得全部教練列表
- **WHEN** 管理員送出 GET 請求
- **THEN** 回傳 HTTP 200，含 providerProfile（包括 is_verified、business_name 等）與分頁 meta

---

### Requirement: 管理員啟用/停用教練帳號
後端 SHALL 提供 `PUT /api/admin/providers/{id}/toggle-active`，行為同會員版本（含停用時撤銷 token）。此外，不論停用或啟用，SHALL 在狀態變更 commit 後使公開課程列表快取失效（機制見 api-cache-layer「課程列表快取失效」）：

- 失效成功時，失效完成之後開始的列表查詢 SHALL 反映新狀態，包括在 commit 前就已開始查詢、於失效後才寫入快取的列表請求存在的情況。此保證自所有服務實例都執行新版本起適用，部署切換期間不在保證範圍內（見 api-cache-layer「課程列表快取失效」）。
- 失效失敗時，toggle SHALL 仍回應 HTTP 200（狀態與 token 撤銷已生效），錯誤以 `report()` 回報。若快取仍可讀寫（只有失效動作失敗），公開課程列表 SHALL 最遲在快取 TTL（180 秒）後反映新狀態；快取服務整個不可用時列表端點本身無法讀取快取，不在此保證範圍內。
- 詳情、時段、評價與預約端點不經過此快取，兩種情況下都 SHALL 立即反映。

#### Scenario: 停用/啟用教練帳號
- **WHEN** 管理員對教練帳號發送 toggle-active 請求
- **THEN** 反轉 is_active，回傳對應訊息；停用時該教練的 `personal_access_tokens` 筆數為 0

#### Scenario: 停用教練後公開列表立即更新（快取清除成功）
- **WHEN** approved 且啟用中的教練 P 有 1 門課程，先呼叫 `GET /api/diving-offers` 讓結果進入快取（P 的課程在列表中），管理員再停用 P，並再次呼叫 `GET /api/diving-offers`
- **THEN** 第二次的列表不含 P 的課程

#### Scenario: 重新啟用教練後公開列表立即恢復（快取清除成功）
- **WHEN** 停用的 approved 教練 P，在公開列表已快取（不含 P 的課程）的情況下被管理員重新啟用，再呼叫 `GET /api/diving-offers`
- **THEN** 列表包含 P 的課程

#### Scenario: 快取清除失敗不影響 toggle 結果
- **WHEN** 公開列表已快取且包含 approved 教練 P 的課程，管理員停用 P，狀態變更已完成，但清除公開課程快取時拋出例外（快取本身仍可讀寫）
- **THEN** 回應 HTTP 200，`data.is_active` 為 false，資料庫中 P 的 `is_active` 為 false、token 筆數為 0；該例外以 `report()` 回報，不回應 500；`GET /api/diving-offers/{P 的課程 id}` 回應 404；經過 180 秒以上後，`GET /api/diving-offers` 不含 P 的課程

#### Scenario: 清除快取發生在狀態變更 commit 之後
- **WHEN** 管理員停用或啟用教練 P
- **THEN** 清除公開課程快取的當下，資料庫 transaction 已經結束，且從資料庫讀到的 P 的 `is_active` 已是新值

#### Scenario: 非管理員不能切換帳號狀態
- **WHEN** 分別以 member token、provider token、未帶 token 呼叫 `PUT /api/admin/members/{id}/toggle-active` 與 `PUT /api/admin/providers/{id}/toggle-active`
- **THEN** member 與 provider 得到 HTTP 403，未帶 token 得到 HTTP 401；目標帳號的 `is_active` 與 token 筆數都不變。admin 呼叫同樣的端點得到 HTTP 200

#### Scenario: 列表查詢期間停用教練，之後的列表不含其課程
- **GIVEN** approved 且啟用中的教練 P 有 1 門課程，公開列表快取尚未建立
- **WHEN** 未登入使用者呼叫 `GET /api/diving-offers`，在該請求讀完列表資料（分頁的筆數查詢與取資料查詢都已執行完畢）之後、寫入快取之前，P 被停用（以 toggle-active 所用的同一個帳號狀態服務完成切換與列表快取失效）；該請求完成後，再呼叫一次 `GET /api/diving-offers`
- **THEN** 第一次回應可以含 P 的課程；第二次回應 200，且不含 P 的課程

### Requirement: 管理員驗證教練（已由審核狀態機取代）
系統 SHALL NOT 提供 `PUT /api/admin/providers/{id}/toggle-verified` 端點（已於 2026-06-12 移除——單鍵切換允許繞過審核狀態機，無原因駁回、未送審直接通過）。教練驗證狀態的變更 SHALL 一律透過 `PUT /api/admin/verifications/{userId}/approve|reject`（見 provider-verification 規格「Admin 審核佇列與裁決」）。

#### Scenario: toggle 端點回 404
- **WHEN** 管理員請求 `PUT /api/admin/providers/{id}/toggle-verified`
- **THEN** 回傳 HTTP 404

#### Scenario: 教練列表仍顯示驗證狀態
- **WHEN** 管理員請求 `GET /api/admin/providers`
- **THEN** 每筆教練的 provider_profile 包含 `verification_status` 與相容用 `is_verified`（accessor，= approved）
