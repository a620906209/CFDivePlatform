<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * 在「列表請求讀完資料」的瞬間插入一次變更，重現列表快取與失效交錯的競態。
 *
 * 分頁先執行筆數查詢、再執行取資料查詢：變更前列表有資料時要在取資料查詢之後觸發，
 * 否則取資料查詢已讀到新狀態，舊程式碼也會通過；列表為空時不會有取資料查詢，改在筆數查詢觸發。
 */
trait FiresDuringOfferListQuery
{
    /**
     * @param  'data'|'count'  $trigger
     * @return \Closure(): int 回傳已觸發次數
     */
    protected function fireOnceDuringOfferListQuery(string $trigger, callable $mutation): \Closure
    {
        $fired = 0;

        // 以 SQLite 的雙引號識別字辨識；測試若改在 MySQL（反引號）執行，觸發次數會是 0，各測試的觸發次數斷言會直接失敗
        DB::listen(function ($query) use ($trigger, $mutation, &$fired) {
            if ($fired > 0 || ! str_contains($query->sql, 'from "diving_offers"')) {
                return;
            }

            $isCount = str_contains($query->sql, 'count(');
            $matches = $trigger === 'count'
                ? $isCount
                : (! $isCount && str_contains($query->sql, 'limit'));

            if (! $matches) {
                return;
            }

            // 先設旗標再變更，避免變更本身的查詢再次觸發
            $fired++;
            $mutation();
        });

        return function () use (&$fired): int {
            return $fired;
        };
    }
}
