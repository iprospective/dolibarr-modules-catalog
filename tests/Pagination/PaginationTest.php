<?php

namespace App\Tests\Pagination;

use App\Pagination\Pagination;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class PaginationTest extends TestCase
{
    public function testPerPageIsRestrictedToTheChoices(): void
    {
        self::assertSame([10, 25, 50, 100, 250, 500, 1000], Pagination::PER_PAGE_CHOICES);
        self::assertSame(250, Pagination::fromRequest(new Request(['per_page' => '250']))->perPage);
        self::assertSame(50, Pagination::fromRequest(new Request(['per_page' => '99999']))->perPage, 'no arbitrary page size');
        self::assertSame(50, Pagination::fromRequest(new Request(['per_page' => '-3']))->perPage);
        self::assertSame(100, Pagination::fromRequest(new Request(), 100)->perPage);
    }

    public function testSlicesAnArrayAndClampsThePage(): void
    {
        $all = range(1, 23);
        $p = Pagination::fromRequest(new Request(['page' => '3', 'per_page' => '10']))->array($all);
        self::assertSame([21, 22, 23], $p->items);
        self::assertSame(3, $p->pages);
        self::assertSame(21, $p->firstIndex());
        self::assertSame(23, $p->lastIndex());

        $beyond = Pagination::fromRequest(new Request(['page' => '99', 'per_page' => '10']))->array($all);
        self::assertSame(3, $beyond->page, 'page beyond the end → last page');
        $negative = Pagination::fromRequest(new Request(['page' => '-2', 'per_page' => '10']))->array($all);
        self::assertSame(1, $negative->page);

        $empty = Pagination::of(1, 10)->array([]);
        self::assertSame([0, 0, 1], [$empty->firstIndex(), $empty->lastIndex(), $empty->pages]);
    }

    public function testCallbackReceivesOffsetAndLimit(): void
    {
        $calls = [];
        $p = Pagination::of(2, 25)->callback(60, function (int $offset, int $limit) use (&$calls) {
            $calls[] = [$offset, $limit];

            return ['x'];
        });
        self::assertSame([[25, 25]], $calls);
        self::assertSame(3, $p->pages);
        self::assertSame([], Pagination::of(1, 25)->callback(0, static fn () => throw new \LogicException('not called'))->items);
    }

    public function testWindowShowsFirstLastAndNeighbours(): void
    {
        $p = Pagination::of(10, 10)->array(range(1, 200));
        self::assertSame([1, null, 8, 9, 10, 11, 12, null, 20], $p->window());
        self::assertSame([1, 2, 3, null, 20], Pagination::of(1, 10)->array(range(1, 200))->window());
        self::assertSame([1], Pagination::of(1, 10)->array([1])->window());
    }
}
