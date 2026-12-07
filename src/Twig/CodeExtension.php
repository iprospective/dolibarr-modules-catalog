<?php

namespace App\Twig;

use App\Entity\Module;
use Doctrine\DBAL\Connection;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Whether the code of a module was fetched (RM4065): the link « Code » of its page. */
final class CodeExtension extends AbstractExtension
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('module_has_code', $this->has(...))];
    }

    public function has(Module $module): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM source_code c JOIN module_source s ON s.id = c.source_id WHERE s.module_id = ? AND c.commit IS NOT NULL LIMIT 1', [$module->getId()]);
    }
}
