<?php

namespace App\Twig;

use App\Catalog\DomainTaxonomy;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** domain_label('stock/lots') → "Produits et stock › Lots, séries et péremption"; domain_choices() for selects. */
final class DomainExtension extends AbstractExtension
{
    public function __construct(private readonly DomainTaxonomy $taxonomy)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('domain_label', fn (?string $path, bool $full = true) => $this->taxonomy->label($path, $full)),
            new TwigFunction('domain_choices', fn () => $this->taxonomy->choices()),
        ];
    }
}
