<?php

namespace App\ListView;

/**
 * A column of a list (templates/_list.html.twig). Its cell is the block "c_<key>" of the cells
 * template of the list; an OPTIONAL column is hidden until the reader adds it with the "Colonnes"
 * menu (the choice is kept in the browser).
 */
final class Column
{
    /**
     * @param ?array{0: 'text'|'select', 1: string, 2: string|array<string, string>} $filter
     *        ['text', filter key, placeholder] or ['select', filter key, [value => label]]
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly bool $sort = false,
        public readonly ?array $filter = null,
        public readonly string $class = '',
        public readonly bool $optional = false,
        public readonly ?string $title = null,
    ) {
    }

    public static function text(string $filterKey, string $placeholder = 'filtrer…'): array
    {
        return ['text', $filterKey, $placeholder];
    }

    /** @param array<string, string> $options */
    public static function select(string $filterKey, array $options): array
    {
        return ['select', $filterKey, $options];
    }
}
