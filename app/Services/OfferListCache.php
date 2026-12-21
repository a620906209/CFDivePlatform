<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 公開課程列表快取的世代 token。
 *
 * 失效時換新 token，列表 key 帶有 token，舊請求事後寫回的舊結果落在不再被讀取的 key，
 * 避免「查詢期間發生失效」時把舊資料寫回目前有效的快取。
 */
class OfferListCache
{
    public const GENERATION_KEY = 'diving_offers:generation';

    /**
     * 必須在查詢資料庫之前呼叫：token 的讀取早於查詢，失效後的請求才一定查到新資料。
     *
     * @param  array<string, mixed>  $params  已正規化的列表參數
     */
    public function key(array $params): string
    {
        $token = Cache::rememberForever(self::GENERATION_KEY, fn () => (string) Str::uuid());

        return 'diving_offers:'.$token.':'.md5(serialize($params));
    }

    /**
     * 必須在資料變更 commit 之後呼叫。用隨機值而非計數器，token 遺失重建時才不會撞上仍存活的舊 key。
     */
    public function invalidate(): void
    {
        Cache::forever(self::GENERATION_KEY, (string) Str::uuid());
    }
}
