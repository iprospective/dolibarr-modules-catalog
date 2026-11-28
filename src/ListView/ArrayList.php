<?php

namespace App\ListView;

use App\Pagination\Pagination;
use App\Pagination\TableState;
use Symfony\Component\HttpFoundation\Request;

/**
 * A small list built in memory (rows of a page: contributors of an editor, dependencies of a
 * module…) filtered, sorted and paginated like the lists of the database (templates/_list.html.twig).
 *
 * $fields: field => function(row) giving its value, used to sort (sort key = field) and to filter
 * (filter key = field: a text filter keeps the rows whose value CONTAINS the text, case and accents
 * ignored; a value given as a list matches when one of its items equals the filter).
 */
final class ArrayList
{
    /**
     * @param ?string                        $ns   namespace of the list (null: the main list of the page)
     * @param list<mixed>                    $rows
     * @param array<string, callable(mixed): mixed> $fields
     *
     * @return array{state: TableState, pager: Pagination}
     */
    public static function build(Request $request, ?string $ns, array $rows, array $fields, string $defaultSort, string $defaultDir = 'asc', int $perPage = 25): array
    {
        $state = TableState::fromRequest($request, array_combine(array_keys($fields), array_keys($fields)), $defaultSort, $defaultDir, $ns);
        foreach ($state->filters as $key => $wanted) {
            if (!isset($fields[$key])) {
                continue;
            }
            $needle = self::fold($wanted);
            $rows = array_filter($rows, static function ($row) use ($fields, $key, $needle, $wanted) {
                $value = $fields[$key]($row);
                if (\is_array($value)) {
                    return \in_array($wanted, array_map('strval', $value), true);
                }

                return str_contains(self::fold((string) $value), $needle);
            });
        }
        $get = $fields[$state->sort];
        usort($rows, static function ($a, $b) use ($get, $state) {
            $x = $get($a);
            $y = $get($b);
            // empty values last, whatever the direction
            if (null === $x || '' === $x || null === $y || '' === $y) {
                return (null === $x || '' === $x) <=> (null === $y || '' === $y);
            }
            $c = \is_string($x) && \is_string($y) ? strnatcasecmp(self::fold($x), self::fold($y)) : $x <=> $y;

            return 'desc' === $state->dir ? -$c : $c;
        });

        return ['state' => $state, 'pager' => Pagination::fromRequest($request, $perPage, $ns)->array($rows)];
    }

    private static function fold(string $s): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($s));

        return false !== $ascii ? $ascii : mb_strtolower($s);
    }
}
