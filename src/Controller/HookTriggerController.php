<?php

namespace App\Controller;

use App\ListView\ArrayList;
use App\ListView\Column;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The hooks and triggers of Dolibarr the modules use (RM3985): what each one is, the modules that use
 * it (with the contexts of a hook and the file that shows it), and the classes of features that go
 * with it.
 */
final class HookTriggerController extends AbstractController
{
    public function __construct(private readonly Connection $db)
    {
    }

    #[Route('/features/hooks', name: 'feature_hook_index', priority: 10)]
    public function hooks(Request $request, \App\Catalog\DomainTaxonomy $taxonomy): Response
    {
        $rows = $this->db->fetchAllAssociative('SELECT h.method, h.label, h.domain, COUNT(mh.id) AS modules, (SELECT COUNT(*) FROM feature_hook fh WHERE fh.hook_id = h.id) AS classes
            FROM dolibarr_hook h LEFT JOIN module_hook mh ON mh.hook_id = h.id GROUP BY h.id');

        return $this->render('hook/index.html.twig', ['kind' => 'hook', 'list' => $this->list($request, $rows, 'method', 'Méthode', $taxonomy)]);
    }

    #[Route('/features/triggers', name: 'feature_trigger_index', priority: 10)]
    public function triggers(Request $request, \App\Catalog\DomainTaxonomy $taxonomy): Response
    {
        $rows = $this->db->fetchAllAssociative('SELECT t.code AS method, t.object, t.action, t.domain, COUNT(mt.id) AS modules, (SELECT COUNT(*) FROM feature_trigger ft WHERE ft.trigger_id = t.id) AS classes
            FROM dolibarr_trigger t LEFT JOIN module_trigger mt ON mt.trigger_id = t.id GROUP BY t.id');
        foreach ($rows as &$r) {
            $r['label'] = null !== $r['object'] ? mb_strtoupper(mb_substr($r['object'], 0, 1)).mb_substr($r['object'], 1).(null !== $r['action'] ? ' : '.$r['action'] : '') : null;
        }

        return $this->render('hook/index.html.twig', ['kind' => 'trigger', 'list' => $this->list($request, $rows, 'code', 'Code', $taxonomy)]);
    }

    /** The contexts of hooks (RM3985): where the modules hook into Dolibarr. */
    #[Route('/features/contexts', name: 'feature_context_index', priority: 10)]
    public function contexts(Request $request, \App\Catalog\DomainTaxonomy $taxonomy): Response
    {
        $rows = $this->db->fetchAllAssociative('SELECT c.name AS method, c.label, c.domain, COUNT(DISTINCT mh.module_id) AS modules, COUNT(DISTINCT mh.hook_id) AS classes
            FROM dolibarr_hook_context c JOIN module_hook_context x ON x.context_id = c.id JOIN module_hook mh ON mh.id = x.module_hook_id GROUP BY c.id');
        $list = $this->list($request, $rows, 'method', 'Contexte', $taxonomy);
        $list['columns'][3] = new Column('classes', 'Hooks', true, null, 'num');

        return $this->render('hook/index.html.twig', ['kind' => 'context', 'list' => $list]);
    }

    #[Route('/features/contexts/{name}', name: 'feature_context_show', priority: 10, requirements: ['name' => '[A-Za-z0-9_-]+'])]
    public function context(string $name, Request $request): Response
    {
        $item = $this->db->fetchAssociative('SELECT id, name, label, domain FROM dolibarr_hook_context WHERE name = ?', [$name]) ?: throw $this->createNotFoundException();
        $rows = $this->db->fetchAllAssociative("SELECT m.module_key, m.name, COALESCE(e.name, m.editor_name) AS editor, m.quality_score AS score, string_agg(h.method, ' ' ORDER BY h.method) AS hooks, MIN(x.origin) AS origin
            FROM module_hook_context x JOIN module_hook mh ON mh.id = x.module_hook_id JOIN dolibarr_hook h ON h.id = mh.hook_id JOIN module m ON m.id = mh.module_id LEFT JOIN editor e ON e.id = m.editor_id
            WHERE x.context_id = ? GROUP BY m.id, e.name", [$item['id']]);
        $hooks = [];
        foreach ($rows as $r) {
            foreach (explode(' ', $r['hooks']) as $h) {
                $hooks[$h] = ($hooks[$h] ?? 0) + 1;
            }
        }
        arsort($hooks);
        $list = ArrayList::build($request, 'modules', $rows, [
            'module' => static fn ($m) => $m['name'].' '.$m['module_key'],
            'editor' => static fn ($m) => $m['editor'],
            'hooks' => static fn ($m) => $m['hooks'],
            'score' => static fn ($m) => $m['score'],
        ], 'module') + ['columns' => [
            new Column('module', 'Module', true, Column::text('module', 'module…')),
            new Column('editor', 'Éditeur', true, Column::text('editor', 'éditeur…')),
            new Column('hooks', 'Hooks implémentés ici', true, Column::text('hooks', 'hook…')),
            new Column('score', 'Score', true, null, 'num'),
        ]];

        // where the core opens it, and the hooks it calls there (RM4205)
        $calls = $this->calls('context', $name);
        $coreHooks = $this->db->fetchAllKeyValue("SELECT name, SUM(count) FROM core_call WHERE kind = 'hook' AND jsonb_exists(contexts::jsonb, ?) GROUP BY name ORDER BY 2 DESC, 1", [$name]);

        return $this->render('hook/context.html.twig', ['item' => $item, 'list' => $list, 'hooks' => $hooks, 'calls' => $calls, 'core_hooks' => $coreHooks]);
    }

    #[Route('/features/hooks/{method}', name: 'feature_hook_show', priority: 10, requirements: ['method' => '[A-Za-z0-9_]+'])]
    public function hook(string $method, Request $request): Response
    {
        $item = $this->db->fetchAssociative('SELECT id, method AS name, label, domain FROM dolibarr_hook WHERE method = ?', [$method]) ?: throw $this->createNotFoundException();
        $modules = $this->db->fetchAllAssociative("SELECT m.module_key, m.name, COALESCE(e.name, m.editor_name) AS editor, m.quality_score AS score, (SELECT json_agg(json_build_object('name', hc.name, 'label', hc.label, 'origin', x.origin) ORDER BY hc.name) FROM module_hook_context x JOIN dolibarr_hook_context hc ON hc.id = x.context_id WHERE x.module_hook_id = mh.id) AS contexts, mh.evidence
            FROM module_hook mh JOIN module m ON m.id = mh.module_id LEFT JOIN editor e ON e.id = m.editor_id WHERE mh.hook_id = ?", [$item['id']]);
        $contexts = [];
        foreach ($modules as &$m) {
            $m['contexts'] = json_decode((string) $m['contexts'], true) ?: [];
            foreach ($m['contexts'] as $c) {
                $contexts[$c['name']] = ($contexts[$c['name']] ?? 0) + 1;
            }
        }
        arsort($contexts);

        return $this->show('hook', $item, $modules, $this->classes('feature_hook', 'hook_id', $item['id']), $request, $contexts, $this->calls('hook', $method));
    }

    #[Route('/features/triggers/{code}', name: 'feature_trigger_show', priority: 10, requirements: ['code' => '[A-Z0-9_]+'])]
    public function trigger(string $code, Request $request): Response
    {
        $item = $this->db->fetchAssociative('SELECT id, code AS name, object, action, domain FROM dolibarr_trigger WHERE code = ?', [$code]) ?: throw $this->createNotFoundException();
        $item['label'] = null !== $item['object'] ? mb_strtoupper(mb_substr($item['object'], 0, 1)).mb_substr($item['object'], 1).(null !== $item['action'] ? ' : '.$item['action'] : '') : null;
        $modules = $this->db->fetchAllAssociative('SELECT m.module_key, m.name, COALESCE(e.name, m.editor_name) AS editor, m.quality_score AS score, mt.evidence
            FROM module_trigger mt JOIN module m ON m.id = mt.module_id LEFT JOIN editor e ON e.id = m.editor_id WHERE mt.trigger_id = ?', [$item['id']]);

        return $this->show('trigger', $item, $modules, $this->classes('feature_trigger', 'trigger_id', $item['id']), $request, [], $this->calls('trigger', $code));
    }

    /**
     * Where the core calls a hook, opens a context or starts a trigger (RM4205), read in its code; hooks
     * are compared without case, as PHP compares the names of methods.
     *
     * @return list<array{file: string, function: string, line: int, count: int, contexts: list<string>, version: string}>
     */
    private function calls(string $kind, string $name): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT file, function, line, count, contexts, version FROM core_call WHERE kind = ? AND '.('hook' === $kind ? 'lower(name) = lower(?)' : 'name = ?').' ORDER BY file, line', [$kind, $name]);

        return array_map(static fn ($r) => ['contexts' => json_decode((string) $r['contexts'], true) ?: []] + $r, $rows);
    }

    private function show(string $kind, array $item, array $modules, array $classes, Request $request, array $contexts, array $calls = []): Response
    {
        $list = ArrayList::build($request, 'modules', $modules, [
            'module' => static fn ($m) => $m['name'].' '.$m['module_key'],
            'editor' => static fn ($m) => $m['editor'],
            'contexts' => static fn ($m) => implode(' ', array_column($m['contexts'] ?? [], 'name')),
            'score' => static fn ($m) => $m['score'],
        ], 'module') + ['columns' => array_values(array_filter([
            new Column('module', 'Module', true, Column::text('module', 'module…')),
            new Column('editor', 'Éditeur', true, Column::text('editor', 'éditeur…')),
            'hook' === $kind ? new Column('contexts', 'Contextes', true, Column::text('contexts', 'contexte…')) : null,
            new Column('score', 'Score', true, null, 'num'),
            new Column('evidence', 'Dans le code'),
        ]))];

        return $this->render('hook/show.html.twig', ['kind' => $kind, 'item' => $item, 'list' => $list, 'classes' => $classes, 'contexts' => $contexts, 'calls' => $calls]);
    }

    /** @return list<array{ref: string, label: string, note: ?string, origin: string}> */
    private function classes(string $table, string $column, int $id): array
    {
        return $this->db->fetchAllAssociative("SELECT f.ref, f.label_fr AS label, x.note, x.origin FROM $table x JOIN feature f ON f.id = x.feature_id WHERE x.$column = ? ORDER BY f.label_fr", [$id]);
    }

    private function list(Request $request, array $rows, string $key, string $keyLabel, \App\Catalog\DomainTaxonomy $taxonomy): array
    {
        $domains = [];
        foreach ($rows as $r) {
            if (null !== $r['domain']) {
                $domains[$r['domain']] = $taxonomy->label($r['domain'], false);
            }
        }
        asort($domains);

        return ArrayList::build($request, null, $rows, [
            'method' => static fn ($r) => $r['method'].' '.$r['label'],
            'domain' => static fn ($r) => [$r['domain'] ?? ''],
            'modules' => static fn ($r) => (int) $r['modules'],
            'classes' => static fn ($r) => (int) $r['classes'],
        ], 'modules', 'desc', 50) + ['columns' => [
            new Column('method', $keyLabel, true, Column::text('method', 'nom ou libellé…')),
            new Column('domain', 'Domaine', false, Column::select('domain', $domains)),
            new Column('modules', 'Modules', true, null, 'num'),
            new Column('classes', 'Classes liées', true, null, 'num'),
        ]];
    }
}
