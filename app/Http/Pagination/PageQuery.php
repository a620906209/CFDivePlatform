<?php

namespace App\Http\Pagination;

final class PageQuery
{
    public const MAX_PER_PAGE = 50;

    public static function resolvePerPage(mixed $value, int $default): int
    {
        $perPage = filter_var($value, FILTER_VALIDATE_INT);

        if ($perPage === false) {
            return $default;
        }

        return max(1, min($perPage, self::MAX_PER_PAGE));
    }

    // 規則刻意與 Paginator::resolveCurrentPage() 相同，讓快取 key 的頁碼與實際查詢的頁碼一致
    public static function resolvePage(mixed $value): int
    {
        $page = filter_var($value, FILTER_VALIDATE_INT);

        if ($page === false || $page < 1) {
            return 1;
        }

        return $page;
    }
}
