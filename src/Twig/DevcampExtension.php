<?php

namespace App\Twig;

use App\Entity\Editor;
use App\Entity\Person;
use Doctrine\DBAL\Connection;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** devcamps(editor|person): the DevCamps where an editor or a contributor was (RM4007), the most recent first. */
final class DevcampExtension extends AbstractExtension
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('devcamps', $this->devcamps(...))];
    }

    /** @return list<array{slug: string, name: string, year: int}> */
    public function devcamps(Editor|Person $actor): array
    {
        [$table, $column] = $actor instanceof Editor ? ['devcamp_editor', 'editor_id'] : ['devcamp_person', 'person_id'];

        return $this->db->fetchAllAssociative("SELECT d.slug, d.name, d.year FROM devcamp d JOIN $table x ON x.devcamp_id = d.id WHERE x.$column = ? ORDER BY d.year DESC, d.name", [$actor->getId()]);
    }
}
