<?php

namespace Tests\Unit;

use App\Http\Pagination\PageQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 公開列表分頁參數正規化（spec: diving-offers-api、review-lifecycle）。
 *
 * per_page=-1 曾讓查詢失去 LIMIT 而回傳全部資料；
 * page 規則若與 Paginator 不一致，快取 key 的頁碼會和實際查詢的頁碼不同。
 */
class PageQueryTest extends TestCase
{
    public static function perPageProvider(): array
    {
        return [
            'null 用預設值' => [null, 12],
            '非數字用預設值' => ['abc', 12],
            '小數用預設值' => ['5.5', 12],
            '陣列用預設值' => [['5'], 12],
            '負數視為 1' => ['-1', 1],
            '0 視為 1' => ['0', 1],
            '1 維持 1' => ['1', 1],
            '50 維持 50' => ['50', 50],
            '51 截斷為 50' => ['51', 50],
            '999 截斷為 50' => ['999', 50],
        ];
    }

    #[DataProvider('perPageProvider')]
    public function test_resolve_per_page_clamps_to_valid_range(mixed $input, int $expected): void
    {
        $this->assertSame($expected, PageQuery::resolvePerPage($input, 12));
    }

    public function test_resolve_per_page_uses_the_given_default(): void
    {
        $this->assertSame(20, PageQuery::resolvePerPage('abc', 20));
    }

    public static function pageProvider(): array
    {
        return [
            'null' => [null, 1],
            '0' => ['0', 1],
            '負數' => ['-3', 1],
            '非數字' => ['abc', 1],
            '尾巴帶字' => ['2abc', 1],
            '前導零' => ['02', 1],
            '超過整數範圍' => ['99999999999999999999', 1],
            '陣列' => [['2'], 1],
            '合法頁碼' => ['2', 2],
        ];
    }

    #[DataProvider('pageProvider')]
    public function test_resolve_page_matches_paginator_rules(mixed $input, int $expected): void
    {
        $this->assertSame($expected, PageQuery::resolvePage($input));
    }
}
