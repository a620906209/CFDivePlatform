## MODIFIED Requirements

### Requirement: OAuth State 驗證測試覆蓋（P2）
測試套件 SHALL 驗證 OAuth callback 的 state 比對邏輯，涵蓋正常、缺失、不符三種情境。

#### Scenario: State 缺失時 redirect 至錯誤頁，且不呼叫 Socialite
- **WHEN** 直接呼叫 `GET /auth/google/callback` 而不帶 `state` 參數（session 無 `oauth_state`）
- **THEN** 後端 redirect 至包含 `error=oauth_failed` 的 URL，不繼續登入流程；Socialite 的 `user()` 不被呼叫

#### Scenario: State 不符時 redirect 至錯誤頁，且不呼叫 Socialite
- **WHEN** callback 帶 `state=wrong_value`，但 session 中 `oauth_state` 為不同值
- **THEN** 後端 redirect 至包含 `error=oauth_failed` 的 URL；Socialite 的 `user()` 不被呼叫

#### Scenario: State 正確時完成 OAuth 登入
- **WHEN** callback 帶的 `state` 與 session 中 `oauth_state` 一致，session 中有發起登入時的 nonce，且 Socialite 回傳 `email_verified` 為 true 的有效 Google user
- **THEN** 後端完成登入，redirect 至前端並附帶一次性代碼（URL fragment `#code=...`），URL 不含 `token=`

#### Scenario: State 成功驗證後從 session 消耗
- **WHEN** callback 帶正確 `state` 完成一次登入後，再次以相同 `state` 呼叫 callback
- **THEN** session 中已無 `oauth_state`，視為 state 缺失，redirect 至 `error=oauth_failed`
