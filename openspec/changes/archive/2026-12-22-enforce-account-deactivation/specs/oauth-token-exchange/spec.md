## MODIFIED Requirements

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
