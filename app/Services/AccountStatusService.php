<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

class AccountStatusService
{
    public function __construct(private readonly OfferListCache $offerListCache) {}

    /**
     * 切換帳號啟用狀態，回傳切換後的 is_active。
     *
     * 停用時在同一個 transaction 內撤銷全部 token，撤銷失敗整筆 rollback，
     * 避免出現「顯示已停用、token 卻還在」的狀態。
     */
    public function toggleActive(User $user): bool
    {
        $isActive = DB::transaction(function () use ($user): bool {
            // 鎖住該列：toggle 不是冪等操作，並發請求必須序列化，否則會少翻一次
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $locked->is_active = ! $locked->is_active;
            $locked->save();

            if (! $locked->is_active) {
                $this->revokeTokens($locked);
            }

            return (bool) $locked->is_active;
        });

        $user->is_active = $isActive;
        $user->syncOriginal();

        // 必須在 commit 之後清除：transaction 內清除會讓並發請求把舊狀態重新寫回快取
        if ($user->role === 'provider') {
            try {
                $this->flushOfferCache();
            } catch (Throwable $e) {
                // 狀態已 commit，回 500 只會讓管理員再按一次而切回去；列表最遲在快取 TTL 後反映
                report($e);
            }
        }

        return $isActive;
    }

    protected function revokeTokens(User $user): void
    {
        $user->tokens()->delete();
    }

    protected function flushOfferCache(): void
    {
        $this->offerListCache->invalidate();
    }
}
