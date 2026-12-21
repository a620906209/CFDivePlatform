# Tasks

## 1. 移除密碼雜湊並補上測試

- [ ] 1.1 [後端] `app/Http/Controllers/API/AuthController.php` 的 `checkUser()`：刪除 `$userData` 中的 `'password_hash' => $targetUser->password`，並把上方「（包含已加密的密碼）」的註解改成不再提到密碼。其餘欄位與回應結構不變（design D1）
- [ ] 1.2 [整合測試] 新增 `tests/Feature/AdminCheckUserTest.php`，對應 Scenario「查詢存在的用戶」：admin 呼叫 `GET /api/admin/check-member/{id}`（member 帶 `memberProfile`）與 `GET /api/admin/check-provider/{id}`（provider 帶 `providerProfile`），都斷言 200、`status` 為 true、`data` 含 `id`／`name`／`email`／`created_at` 且值正確，`profile.user_id` 等於該用戶 id
- [ ] 1.3 [整合測試] `AdminCheckUserTest`，對應 Scenario「回應不包含密碼雜湊」：兩個端點都斷言 `assertJsonMissingPath('data.password_hash')`、`assertJsonMissingPath('data.password')`，並讀出 `User::find($id)->getAuthPassword()`，先斷言它是非空字串（避免因為空字串而讓斷言必然成立），再斷言 `$response->getContent()` 不含該字串（design D2）。在 1.1 之前執行，這個測試必須失敗
- [ ] 1.4 [整合測試] `AdminCheckUserTest`，對應 Scenario「id 不存在或角色不符」：不存在的 id → 404 且 `status` 為 false；以 check-member 查 provider、以 check-provider 查 member → 404 且 `status` 為 false
- [ ] 1.5 [整合測試] `AdminCheckUserTest`，對應 Scenario「非管理員角色不可查詢」與「未登入不可查詢」：member、provider 的 token 呼叫兩個端點 → 403、`status` 為 false，且回應不含 `data` 鍵；未登入 → 401（CLAUDE.md 授權規範的跨角色測試）

## 2. 文件

- [ ] 2.1 [後端] `app/Docs/AdminApiDoc.php` 的 `checkMember()`／`checkProvider()` 註解：summary 與 description 改為「查詢指定會員／教練的基本資料與 profile」，200 回應改為 `status`（boolean）、`data`（`id`、`name`、`email`、`created_at`）、`profile`（object），**不列出** `password_hash`；補上 404（`ApiErrorResponse`）。確認方式：`php artisan l5-swagger:generate` 執行成功，產生的 `storage/api-docs/api-docs.json` 中這兩個 path 不含 `password_hash` 也不含 `exists`

## 3. 驗證

- [ ] 3.1 [整合測試] 在 `cfdive-test-gd` 容器執行 `php artisan test`，全部通過（含 `AdminEndpointAuthTest`，確認迴歸）；對變更過的檔案執行 `./vendor/bin/pint --test`
- [ ] 3.2 [整合測試] `openspec validate remove-password-hash-exposure` 通過

## Workflow follow-up

- 實作完成後，依序執行 `hardener` → `strict-reviewer`；實作 PR 與歸檔 PR 分開。
- 歸檔時同步 `openspec/specs/admin-auth/spec.md`，並在 `docs/analysis/2026-12-21-security-review.md` 勾選 S3。
