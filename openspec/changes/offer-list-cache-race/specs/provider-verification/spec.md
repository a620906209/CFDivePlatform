## MODIFIED Requirements

### Requirement: Admin 審核佇列與裁決
Admin SHALL 能查詢審核佇列（`GET /api/admin/verifications?status=pending`，預設 pending，含教練資料與證照 URL），並對 `pending` 教練執行通過（`PUT /api/admin/verifications/{userId}/approve`）或駁回（`PUT /api/admin/verifications/{userId}/reject`，`reason` 必填、max 500）。Admin SHALL 能駁回 `approved` 教練（撤銷驗證，原因必填）。裁決後 SHALL 使公開課程列表快取失效（機制見 api-cache-layer「課程列表快取」），可見性立即生效。原 `PUT /api/admin/providers/{id}/toggle-verified` 端點已移除。

#### Scenario: 通過審核
- **WHEN** Admin 對 pending 教練執行 approve
- **THEN** 狀態轉 `approved`，教練課程立即恢復公開可見性（不受 180 秒快取影響）

#### Scenario: 駁回需附原因
- **WHEN** Admin 執行 reject 未帶 `reason`
- **THEN** 回傳 HTTP 422，狀態不變

#### Scenario: 撤銷已通過教練
- **WHEN** Admin 對 approved 教練執行 reject 並附原因
- **THEN** 狀態轉 `rejected`，課程立即從公開列表消失；既有預約照常

#### Scenario: 舊 toggle 端點已移除
- **WHEN** 任何人請求 `PUT /api/admin/providers/{id}/toggle-verified`
- **THEN** 回傳 HTTP 404

#### Scenario: 列表查詢期間撤銷驗證，之後的列表不含其課程
- **GIVEN** approved 且啟用中的教練 P 有 1 門課程，公開列表快取尚未建立
- **WHEN** 未登入使用者呼叫 `GET /api/diving-offers`，在該請求讀完列表資料（分頁的筆數查詢與取資料查詢都已執行完畢）之後、寫入快取之前，P 的驗證狀態改為 `rejected` 並完成列表快取失效（與 reject 端點相同的步驟）；該請求完成後，再呼叫一次 `GET /api/diving-offers`
- **THEN** 第二次回應 200，且不含 P 的課程

#### Scenario: 列表查詢期間通過審核，之後的列表包含其課程
- **GIVEN** pending 教練 P 有 1 門課程，公開列表快取尚未建立
- **WHEN** 未登入使用者呼叫 `GET /api/diving-offers`，在該請求讀完列表資料（此時筆數為 0，只有筆數查詢）之後、寫入快取之前，P 的驗證狀態改為 `approved` 並完成列表快取失效（與 approve 端點相同的步驟）；該請求完成後，再呼叫一次 `GET /api/diving-offers`
- **THEN** 第二次回應 200，且包含 P 的課程

### Requirement: 未通過審核教練的課程不對公開端點曝光
公開課程端點（`GET /api/diving-offers` 列表、`GET /api/diving-offers/{id}` 詳情、`/{id}/schedules`、`/{id}/reviews`）SHALL 僅回傳符合以下任一條件的課程：(a) `provider_id` 為 null（平台自有資料）；(b) 課程所屬教練 `verification_status = 'approved'`，且教練帳號為啟用狀態（`users.is_active = true`）。其餘情況（unsubmitted / pending / rejected、無 ProviderProfile，或教練帳號已停用）的課程在列表中排除、詳情與子端點回傳 404。列表經過 180 秒快取：教練狀態改變後，列表以 api-cache-layer「課程列表快取」的失效機制反映，失效成功後開始的列表查詢 SHALL 符合上述條件（自所有服務實例都執行新版本起適用，部署切換期間不在保證範圍內，見 api-cache-layer「課程列表快取」）；詳情與子端點不經快取，一律立即符合。

#### Scenario: approved 教練的課程正常曝光
- **WHEN** 匿名使用者請求公開課程端點
- **THEN** approved 且啟用中教練的課程出現在結果中，詳情/時段/評價端點照常回傳

#### Scenario: 非 approved 教練的課程不曝光
- **WHEN** 課程教練狀態為 unsubmitted / pending / rejected
- **THEN** 列表排除該課程，詳情/時段/評價端點回傳 404

#### Scenario: 停用教練的課程不曝光
- **WHEN** 課程教練為 approved，但帳號 `is_active = false`
- **THEN** `GET /api/diving-offers` 列表排除該課程；`GET /api/diving-offers/{id}`、`/{id}/schedules`、`/{id}/reviews` 皆回傳 404

#### Scenario: provider_id 為 null 的課程不受限
- **WHEN** 匿名使用者請求公開課程端點，課程的 `provider_id` 為 null
- **THEN** 課程正常曝光
