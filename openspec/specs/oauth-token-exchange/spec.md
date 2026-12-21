# oauth-token-exchange Specification

## Purpose
定義 Google 登入完成後，後端如何把登入結果安全交給前端：以發起登入時的 nonce 綁定、只能使用一次的短期代碼，取代直接把 Sanctum token 放進 URL，用來防止 login CSRF 與 token 經由 URL 外洩。

## Requirements

### Requirement: 發起 Google 登入時必須帶 nonce
`GET /api/auth/google/redirect` SHALL 要求 query 參數 `nonce`，格式為 64 個小寫十六進位字元。缺少或格式不符時，SHALL 導向 `{frontend_url}/login?error=oauth_failed`，不導向 Google，也不寫入 OAuth state。格式正確時，SHALL 把 nonce 存入 session，供 callback 使用；既有的 state 規則（`oauth-state-validation`）不變。

#### Scenario: 帶合法 nonce 發起登入
- **WHEN** 呼叫 `GET /api/auth/google/redirect?nonce=<64 個小寫十六進位字元>`
- **THEN** 回應 302 導向 Google，URL 含 `state` 參數；session 中有該 nonce 與 `oauth_state`

#### Scenario: 缺少 nonce
- **WHEN** 呼叫 `GET /api/auth/google/redirect`，不帶 `nonce`
- **THEN** 回應 302，導向包含 `error=oauth_failed` 的前端 URL；session 中沒有 `oauth_state`

#### Scenario: nonce 格式不符
- **WHEN** 呼叫 `GET /api/auth/google/redirect?nonce=abc`
- **THEN** 回應 302，導向包含 `error=oauth_failed` 的前端 URL

### Requirement: callback 以一次性代碼取代 token
OAuth callback 成功時，SHALL NOT 在 URL 中放入 Sanctum token，也 SHALL NOT 在此時建立 token。系統 SHALL 產生至少 32 bytes 隨機值的代碼，把「代碼 → 使用者與 session 中的 nonce」存入 cache，有效期 60 秒，並導向 `{frontend_url}/auth/callback#code=<代碼>`。callback SHALL 在 state 驗證通過後、向 Google 取得使用者資料之前取出 session 中的 nonce；沒有 nonce 時，SHALL 導向 `{frontend_url}/login?error=oauth_failed`，不向 Google 取得資料，也不寫入任何 `users`、`social_accounts`。

#### Scenario: 登入成功導向帶代碼
- **WHEN** state 與 nonce 都在 session 中，Google 回傳已綁定的會員
- **THEN** 回應 302，URL 包含 `/auth/callback#code=`，不含 `token=`；該會員的 Sanctum token 數量不變

#### Scenario: session 沒有 nonce
- **WHEN** state 正確，但 session 中沒有 nonce
- **THEN** 回應 302，導向包含 `error=oauth_failed` 的 URL，不含 `#code=`；Socialite 沒有被呼叫取得使用者資料，`users`、`social_accounts` 筆數不變

### Requirement: 以代碼換取 token
`POST /api/auth/google/exchange` SHALL 接收 `code` 與 `nonce`（皆為必填字串），不需要登入。代碼存在、未過期、未使用，且 nonce 與代碼綁定的值相同時，SHALL 回應 HTTP 200 `{ status: true, data: { token } }`，並使代碼失效。其餘情況（代碼不存在、已過期、已使用、nonce 不符、對應的使用者已不存在、使用者角色已不是 `member`、使用者已被停用）SHALL 一律回應 HTTP 401 `{ status: false, message: "登入代碼無效或已過期" }`，各情況不可區分。

#### Scenario: 正確的代碼與 nonce
- **WHEN** 以 callback 產生的代碼與發起登入時的 nonce 呼叫 exchange
- **THEN** 回應 200，`data.token` 可用於 `GET /api/member/profile` 並得到 200；該會員的 Sanctum token 數量加 1

#### Scenario: 代碼只能使用一次
- **WHEN** 同一組代碼與 nonce 第二次呼叫 exchange
- **THEN** 回應 401，`message` 為「登入代碼無效或已過期」

#### Scenario: nonce 不符（login CSRF）
- **WHEN** 以攻擊者帳號產生的代碼，搭配受害者瀏覽器中不同的 nonce 呼叫 exchange
- **THEN** 回應 401，不發出 token

#### Scenario: 代碼過期
- **WHEN** 代碼產生超過 60 秒後才呼叫 exchange
- **THEN** 回應 401

#### Scenario: 代碼對應的使用者已被刪除
- **WHEN** callback 產生代碼後、呼叫 exchange 前，該使用者被刪除
- **THEN** 回應 401，`message` 為「登入代碼無效或已過期」，`personal_access_tokens` 筆數不變

#### Scenario: 代碼對應的使用者角色已不是 member
- **WHEN** callback 產生代碼後、呼叫 exchange 前，該使用者的角色被改為 `provider`
- **THEN** 回應 401，`message` 為「登入代碼無效或已過期」，`personal_access_tokens` 筆數不變

#### Scenario: 代碼對應的使用者已被停用
- **WHEN** callback 產生代碼後、呼叫 exchange 前，管理員停用該會員（`is_active = false`）
- **THEN** 回應 401，`message` 為「登入代碼無效或已過期」，`personal_access_tokens` 筆數不變

#### Scenario: 缺少欄位
- **WHEN** 呼叫 exchange 時沒有 `code` 或沒有 `nonce`
- **THEN** 回應 422，`status` 為 `false`，`errors` 含缺少的欄位

#### Scenario: 各角色呼叫 exchange 的結果只取決於代碼
- **WHEN** 分別以未登入、member token、provider token、admin token 呼叫 exchange，且帶入無效的代碼
- **THEN** 四種情況都回應 401；帶入有效代碼與相符 nonce 時，回應 200，且發出的 token 屬於代碼所對應的會員，而不是呼叫者

### Requirement: exchange 端點限制頻率
`POST /api/auth/google/exchange` SHALL 依來源限制每分鐘最多 10 次請求，超過時回應 HTTP 429。

#### Scenario: 超過頻率上限
- **WHEN** 同一來源在一分鐘內第 11 次呼叫 exchange
- **THEN** 回應 429
