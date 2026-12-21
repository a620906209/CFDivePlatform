<?php

namespace App\Docs;

use OpenApi\Annotations as OA;

/**
 * @OA\Tag(
 *     name="Google OAuth",
 *     description="Google OAuth 2.0 社群登入"
 * )
 */
class AuthSupplementDoc
{
    /**
     * 發起 Google 登入
     *
     * @OA\Get(
     *     path="/auth/google/redirect",
     *     summary="發起 Google 登入",
     *     description="由瀏覽器直接導航（不是 XHR）。前端先產生 nonce 並存在 sessionStorage，再帶著 nonce 導航到此端點；成功時 302 導向 Google 授權頁。不申請離線權限",
     *     operationId="googleRedirect",
     *     tags={"Google OAuth"},
     *
     *     @OA\Parameter(
     *         name="nonce",
     *         in="query",
     *         required=true,
     *         description="前端產生的 32 bytes 隨機值，64 個小寫十六進位字元；之後換 token 時必須帶同一個值",
     *
     *         @OA\Schema(type="string", pattern="^[0-9a-f]{64}$")
     *     ),
     *
     *     @OA\Response(
     *         response=302,
     *         description="nonce 合法時導向 Google 授權頁（URL 含 state）；缺少或格式不符時導向 {frontend_url}/login?error=oauth_failed"
     *     )
     * )
     */
    public function googleRedirect() {}

    /**
     * Google OAuth 回調
     *
     * @OA\Get(
     *     path="/auth/google/callback",
     *     summary="Google OAuth 回調",
     *     description="由 Google 導回的瀏覽器呼叫。成功時不回傳 token，而是導向前端並在 URL fragment 帶一次性代碼，前端需呼叫 POST /auth/google/exchange 換取 token",
     *     operationId="googleCallback",
     *     tags={"Google OAuth"},
     *
     *     @OA\Parameter(
     *         name="code",
     *         in="query",
     *         required=true,
     *         description="Google 授權碼",
     *
     *         @OA\Schema(type="string")
     *     ),
     *
     *     @OA\Parameter(
     *         name="state",
     *         in="query",
     *         required=true,
     *         description="OAuth state 參數，必須與發起登入時存入 session 的值相同",
     *
     *         @OA\Schema(type="string")
     *     ),
     *
     *     @OA\Response(
     *         response=302,
     *         description="成功：導向 {frontend_url}/auth/callback#code=<一次性代碼>（60 秒內有效）。失敗：導向 {frontend_url}/login?error=<錯誤碼>，錯誤碼為 oauth_failed（state／nonce 驗證失敗或處理錯誤）、oauth_email_exists（此 email 已註冊，不自動綁定）、oauth_email_unverified（Google email 未驗證）、account_disabled（此會員帳號已被停用，不會發出登入代碼）"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="此 Google 帳號綁定的使用者不是會員",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="status", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="只有會員可以使用 Google 登入")
     *         )
     *     )
     * )
     */
    public function googleCallback() {}

    /**
     * 以一次性代碼換取 token
     *
     * @OA\Post(
     *     path="/auth/google/exchange",
     *     summary="以一次性代碼換取 token",
     *     description="不需要登入。代碼只能使用一次，不論 nonce 是否相符，呼叫後代碼即失效。每個來源每分鐘最多 10 次",
     *     operationId="googleExchange",
     *     tags={"Google OAuth"},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"code","nonce"},
     *
     *             @OA\Property(property="code", type="string", maxLength=128, description="callback 導向 URL fragment 中的 code"),
     *             @OA\Property(property="nonce", type="string", maxLength=128, description="發起登入時使用的 nonce")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="換取成功",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="status", type="boolean", example=true),
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="token", type="string", example="1|abcdef1234567890")
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=401,
     *         description="代碼不存在、已過期、已使用、nonce 不符，或對應的使用者已不存在、不是會員或已停用（各情況回應相同）",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="status", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="登入代碼無效或已過期")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=422,
     *         description="缺少 code 或 nonce",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="status", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="驗證失敗"),
     *             @OA\Property(property="errors", type="object")
     *         )
     *     ),
     *
     *     @OA\Response(response=429, description="超過頻率限制")
     * )
     */
    public function googleExchange(): void {}
}
