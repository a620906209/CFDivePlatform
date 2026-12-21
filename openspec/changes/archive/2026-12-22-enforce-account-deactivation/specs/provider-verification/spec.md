## MODIFIED Requirements

### Requirement: 未通過審核教練的課程不對公開端點曝光
公開課程端點（`GET /api/diving-offers` 列表、`GET /api/diving-offers/{id}` 詳情、`/{id}/schedules`、`/{id}/reviews`）SHALL 僅回傳符合以下任一條件的課程：(a) `provider_id` 為 null（平台自有資料）；(b) 課程所屬教練 `verification_status = 'approved'`，且教練帳號為啟用狀態（`users.is_active = true`）。其餘情況（unsubmitted / pending / rejected、無 ProviderProfile，或教練帳號已停用）的課程在列表中排除、詳情與子端點回傳 404。列表經過 180 秒快取：教練狀態改變後，列表的排除以 admin-user-management「管理員啟用/停用教練帳號」所定義的快取清除為準，其已知限制（舊請求在清除後寫回快取時，最長 180 秒）同樣適用於此；詳情與子端點不經快取，不受此限制。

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

### Requirement: 未通過審核教練的課程不可建立新預約
`POST /api/member/bookings` SHALL 在建立預約前驗證 schedule 所屬課程可預約（`provider_id` 為 null，或教練 `verification_status = 'approved'` 且帳號為啟用狀態），不符時回傳 HTTP 422，不建立預約。既有預約（pending / confirmed / completed）SHALL 不受教練驗證狀態或帳號啟用狀態變動影響：pending 依既有排程逾期失效、confirmed 依既有排程完成、completed 可正常評價。教練被撤銷驗證時仍可處理 pending、confirmed 的聊天與完課流程；教練帳號被停用時無法再登入處理（見 `account-deactivation`），會員端的聊天照常可用。

#### Scenario: 未通過審核教練課程的新預約被拒絕
- **WHEN** 會員以非 approved 教練課程的 schedule_id 送出預約
- **THEN** 回傳 HTTP 422，`{ status: false, message: "此課程目前不開放預約" }`，不建立 Booking

#### Scenario: 停用教練課程的新預約被拒絕
- **WHEN** 會員以 approved 但帳號已停用的教練課程的 schedule_id 送出預約
- **THEN** 回傳 HTTP 422，`{ status: false, message: "此課程目前不開放預約" }`，不建立 Booking，時段的 `current_participants` 不變

#### Scenario: 教練被撤銷驗證後既有預約照常
- **WHEN** 教練在預約 confirmed 之後被撤銷驗證（approved→rejected）
- **THEN** 該預約的聊天、完課、評價流程照常運作；僅新預約被擋

#### Scenario: 教練被停用後既有預約維持原狀
- **WHEN** 會員 M 對教練 P 有一筆 confirmed 預約與一筆 pending 預約，管理員停用 P
- **THEN** 停用當下兩筆預約的狀態都不變；M 仍可以對 confirmed 那筆預約 `GET /api/bookings/{booking}/messages` 讀取聊天（HTTP 200），並以 `POST /api/bookings/{booking}/messages` 留言（HTTP 201）（聊天本來就只開放 confirmed／completed 預約）
- **AND** 建立超過 48 小時的 pending 預約由 `app:expire-pending-bookings` 轉為 expired；日期已過的 confirmed 預約由 `app:complete-finished-bookings` 轉為 completed
- **AND** 預約 completed 後，M 可以 `POST /api/member/reviews` 評價該課程（HTTP 201）
