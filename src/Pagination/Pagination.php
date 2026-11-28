<?php

namespace App\Pagination;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpFoundation\Request;

/**
 * One page of a list. Read from the request (?page=…&per_page=…), filled from a
 * Doctrine query, an array or a callback. The number per page is restricted to
 * PER_PAGE_CHOICES; an out-of-range page is clamped to the last one.
 */
final class Pagination
{
    public const PER_PAGE_CHOICES = [10, 25, 50, 100, 250, 500, 1000];
    public const DEFAULT_PER_PAGE = 50;

    public int $total = 0;
    public int $pages = 1;
    public array $items = [];

    private function __construct(public int $page, public readonly int $perPage, public readonly ?string $ns = null)
    {
    }

    /** $ns: the namespace of the list in the query string (several lists on a page, see TableState). */
    public static function fromRequest(Request $request, ?int $defaultPerPage = null, ?string $ns = null): self
    {
        $defaultPerPage ??= self::defaultPerPage();
        $q = TableState::params($request, $ns);
        $perPage = is_numeric($q['per_page'] ?? null) ? (int) $q['per_page'] : $defaultPerPage;
        if (!in_array($perPage, self::PER_PAGE_CHOICES, true)) {
            $perPage = $defaultPerPage;
        }

        return new self(max(1, is_numeric($q['page'] ?? null) ? (int) $q['page'] : 1), $perPage, $ns);
    }

    /** Lines per page of a main list (administration › Configuration › Affichage). */
    public static function defaultPerPage(): int
    {
        $n = (int) \App\Account\AppSettings::value('per_page_default');

        return in_array($n, self::PER_PAGE_CHOICES, true) ? $n : self::DEFAULT_PER_PAGE;
    }

    public static function of(int $page, int $perPage, ?string $ns = null): self
    {
        return new self(max(1, $page), in_array($perPage, self::PER_PAGE_CHOICES, true) ? $perPage : self::defaultPerPage(), $ns);
    }

    /** Paginates a query; set $fetchJoinCollection when the query fetch-joins a collection. */
    public function query(QueryBuilder $qb, bool $fetchJoinCollection = false): self
    {
        $paginator = new Paginator($qb, $fetchJoinCollection);
        $this->setTotal(count($paginator));
        $paginator->getQuery()->setFirstResult($this->offset())->setMaxResults($this->perPage);
        $this->items = iterator_to_array($paginator, false);

        return $this;
    }

    public function array(array $all): self
    {
        $this->setTotal(count($all));
        $this->items = array_slice(array_values($all), $this->offset(), $this->perPage);

        return $this;
    }

    /** @param callable(int $offset, int $limit): array $fetch */
    public function callback(int $total, callable $fetch): self
    {
        $this->setTotal($total);
        $this->items = 0 === $total ? [] : $fetch($this->offset(), $this->perPage);

        return $this;
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    public function firstIndex(): int
    {
        return 0 === $this->total ? 0 : $this->offset() + 1;
    }

    public function lastIndex(): int
    {
        return min($this->total, $this->offset() + $this->perPage);
    }

    /**
     * Page numbers to show around the current one; null marks a gap.
     *
     * @return list<int|null>
     */
    public function window(int $around = 2): array
    {
        $out = [];
        $previous = 0;
        for ($p = 1; $p <= $this->pages; ++$p) {
            if (1 === $p || $p === $this->pages || abs($p - $this->page) <= $around) {
                if ($p - $previous > 1) {
                    $out[] = null;
                }
                $out[] = $p;
                $previous = $p;
            }
        }

        return $out;
    }

    private function setTotal(int $total): void
    {
        $this->total = $total;
        $this->pages = max(1, (int) ceil($total / $this->perPage));
        $this->page = min($this->page, $this->pages);
    }
}
