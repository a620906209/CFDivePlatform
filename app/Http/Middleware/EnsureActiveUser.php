<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // is_active 沒有 cast，值為 0/1；沒有使用者時交給 auth:sanctum 回 401
        if ($user !== null && ! $user->is_active) {
            return response()->json(['status' => false, 'message' => '帳號已被停用'], 403);
        }

        return $next($request);
    }
}
