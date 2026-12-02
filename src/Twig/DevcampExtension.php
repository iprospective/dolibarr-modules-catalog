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
        return [new TwigFunction('devcamps', $this->devcamps(...)), new TwigFunction('editor_team', $this->team(...)), new TwigFunction('module_contributors', $this->moduleContributors(...)), new TwigFunction('core_history_known', $this->coreHistoryKnown(...)), new TwigFunction('person_editors', $this->personEditors(...))];
    }

    /**
     * The team of an editor (RM4009): its members (not refused) and the people who committed in its
     * modules, with the points they give.
     *
     * @return array{members: int, contributors: int, points: float}
     */
    public function team(Editor $editor): array
    {
        $members = (int) $this->db->fetchOne("SELECT COUNT(DISTINCT COALESCE(p.owner_id, p.id)) FROM editor_member m JOIN person p ON p.id = m.person_id
            WHERE m.editor_id = ? AND NOT EXISTS (SELECT 1 FROM editor_member_decision d WHERE d.editor_slug = ? AND d.login = p.login AND NOT d.member)", [$editor->getId(), $editor->getSlug()]);
        $contributors = (int) $this->db->fetchOne('SELECT COUNT(DISTINCT COALESCE(p.owner_id, p.id)) FROM module_contribution c JOIN module m ON m.id = c.module_id JOIN person p ON p.id = c.person_id WHERE m.editor_id = ? AND NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = \'admin:real\')', [$editor->getId()]);

        return ['members' => $members, 'contributors' => $contributors, 'points' => \App\Quality\ReputationScorer::teamPoints($members, $contributors)];
    }

    /**
     * The editors a person belongs to (itself or one of its accounts), the current ones first, without
     * those an administrator ruled out.
     *
     * @return list<array{slug: string, name: string, since: ?string, until: ?string}>
     */
    public function personEditors(\App\Entity\Person $person): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT e.slug, e.name, MIN(m.since)::text AS since, CASE WHEN BOOL_OR(m.until IS NULL) THEN NULL ELSE MAX(m.until)::text END AS until
            FROM editor_member m JOIN person p ON p.id = m.person_id JOIN editor e ON e.id = m.editor_id
            WHERE (p.id = ? OR p.owner_id = ?)
              AND NOT EXISTS (SELECT 1 FROM editor_member_decision d WHERE d.editor_slug = e.slug AND d.login = p.login AND NOT d.member)
            GROUP BY e.slug, e.name ORDER BY (CASE WHEN BOOL_OR(m.until IS NULL) THEN 0 ELSE 1 END), MAX(COALESCE(m.until, CURRENT_DATE)) DESC, e.name
            SQL, [$person->getId(), $person->getId()]);
    }

    /** The git history of the core has been read (RM4009): without it, no editor has commits in the core. */
    public function coreHistoryKnown(): bool
    {
        return (bool) $this->db->fetchOne("SELECT EXISTS (SELECT 1 FROM person_email_month WHERE scope = '@core')");
    }

    /** The people who committed in a module, forks included (RM4009), the accounts of one person once. */
    public function moduleContributors(\App\Entity\Module $module): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(DISTINCT COALESCE(p.owner_id, p.id)) FROM module_contribution c JOIN person p ON p.id = c.person_id WHERE c.module_id = ?', [$module->getId()]);
    }

    /** @return list<array{slug: string, name: string, year: int}> */
    public function devcamps(Editor|Person $actor): array
    {
        [$table, $column] = $actor instanceof Editor ? ['devcamp_editor', 'editor_id'] : ['devcamp_person', 'person_id'];

        return $this->db->fetchAllAssociative("SELECT d.slug, d.name, d.year FROM devcamp d JOIN $table x ON x.devcamp_id = d.id WHERE x.$column = ? ORDER BY d.year DESC, d.name", [$actor->getId()]);
    }
}
