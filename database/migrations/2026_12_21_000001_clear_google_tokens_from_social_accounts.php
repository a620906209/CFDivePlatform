<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * 系統從未使用保存的 Google token，留著只會在 DB 或備份外洩時擴大影響。
     * 只清資料、不刪欄位：刪欄位需另一次部署（先擴充、後收斂）。可重跑。
     */
    public function up(): void
    {
        DB::table('social_accounts')
            ->where(function ($query) {
                $query->whereNotNull('access_token')
                    ->orWhereNotNull('refresh_token')
                    ->orWhereNotNull('expires_in');
            })
            ->update([
                'access_token' => null,
                'refresh_token' => null,
                'expires_in' => null,
            ]);
    }

    /**
     * 清掉的 token 無法還原，故不做任何事
     */
    public function down(): void
    {
        //
    }
};
