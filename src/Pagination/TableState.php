<?php

namespace App\Pagination;

use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sort and per-column filters of a list, read from the request:
 * ?sort=<column>&dir=asc|desc&f[<column>]=<value>. Only whitelisted sort
 * columns are accepted (their DQL expression comes from the controller,
 * never from the request).
 */
final class TableState
{
    /** @param array<string, string> $filters */
    private function __construct(
        public readonly string $sort,
        public readonly string $dir,
        public readonly array $filters,
        private readonly array $sortable,
    ) {
    }

    /**
     * @param array<string, string> $sortable column => DQL expression
     */
    public static function fromRequest(Request $request, array $sortable, string $defaultSort, string $defaultDir = 'asc'): self
    {
        $sort = $request->query->getString('sort', $defaultSort);
        if (!isset($sortable[$sort])) {
            $sort = $defaultSort;
        }
        $dir = 'desc' === strtolower($request->query->getString('dir', $defaultDir)) ? 'desc' : 'asc';
        $filters = [];
        foreach ((array) $request->query->all('f') as $key => $value) {
            if (is_string($key) && is_string($value) && '' !== trim($value)) {
                $filters[$key] = trim($value);
            }
        }

        return new self($sort, $dir, $filters, $sortable);
    }

    public function filter(string $key): ?string
    {
        return $this->filters[$key] ?? null;
    }

    public function like(string $key): ?string
    {
        $v = $this->filter($key);

        return null === $v ? null : '%'.mb_strtolower($v).'%';
    }

    public function applySort(QueryBuilder $qb, ?string $tieBreaker = null): QueryBuilder
    {
        $qb->orderBy($this->sortable[$this->sort], strtoupper($this->dir));
        if (null !== $tieBreaker) {
            $qb->addOrderBy($tieBreaker, 'ASC');
        }

        return $qb;
    }

    public function expression(): string
    {
        return $this->sortable[$this->sort];
    }
}
