<?php

namespace App\Pagination;

use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sort and per-column filters of a list, read from the request:
 * ?sort=<column>&dir=asc|desc&f[<column>]=<value>. Only whitelisted sort
 * columns are accepted (their DQL expression comes from the controller,
 * never from the request).
 *
 * Several lists on one page: each has its NAMESPACE ($ns), its parameters are then
 * ?<ns>[sort]=…&<ns>[dir]=…&<ns>[f][…]=…&<ns>[page]=… (the main list of a page keeps the
 * plain parameters, $ns = null).
 */
final class TableState
{
    /** @param array<string, string> $filters */
    private function __construct(
        public readonly string $sort,
        public readonly string $dir,
        public readonly array $filters,
        private readonly array $sortable,
        public readonly ?string $ns = null,
    ) {
    }

    /** @return array<string, mixed> the parameters of a list in the query string */
    public static function params(Request $request, ?string $ns): array
    {
        if (null === $ns) {
            return $request->query->all();
        }
        $all = $request->query->all($ns);

        return \is_array($all) ? $all : [];
    }

    /**
     * @param array<string, string> $sortable column => DQL expression
     */
    public static function fromRequest(Request $request, array $sortable, string $defaultSort, string $defaultDir = 'asc', ?string $ns = null): self
    {
        $q = self::params($request, $ns);
        $sort = \is_string($q['sort'] ?? null) ? $q['sort'] : $defaultSort;
        if (!isset($sortable[$sort])) {
            $sort = $defaultSort;
        }
        $dir = 'desc' === strtolower(\is_string($q['dir'] ?? null) ? $q['dir'] : $defaultDir) ? 'desc' : 'asc';
        $filters = [];
        foreach ((array) ($q['f'] ?? []) as $key => $value) {
            if (is_string($key) && is_string($value) && '' !== trim($value)) {
                $filters[$key] = trim($value);
            }
        }

        return new self($sort, $dir, $filters, $sortable, $ns);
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
