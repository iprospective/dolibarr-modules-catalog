<?php

namespace App\Editor;

use App\Entity\Editor;
use App\Entity\EditorMember;
use App\Entity\EditorMemberDecision;
use App\Entity\Person;
use App\Entity\User;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;

/** The members of an editor (RM3995): contributors tied to it, each link with its origin. */
final class EditorMembers
{
    /** @var array<string, Person> */
    private array $people = [];

    public function __construct(private readonly EntityManagerInterface $em, private readonly PersonRepository $persons)
    {
    }

    /** @return list<EditorMember> */
    public function of(Editor $editor): array
    {
        return $this->em->getRepository(EditorMember::class)->findBy(['editor' => $editor]);
    }

    /**
     * The members found for one origin become these GitHub accounts: links added, the ones of this
     * origin no longer found removed, the links of the other origin left as they are.
     *
     * @param list<string> $logins
     */
    public function sync(Editor $editor, string $origin, array $logins): void
    {
        $wanted = array_fill_keys(array_map('mb_strtolower', $logins), true);
        $existing = [];
        foreach (null === $editor->getId() ? [] : $this->of($editor) as $m) {
            $login = (string) $m->getPerson()->getLogin();
            $existing[$login] = $m;
            if ($m->getOrigin() === $origin && !isset($wanted[$login])) {
                $this->em->remove($m);
            }
        }
        foreach (array_keys($wanted) as $login) {
            if (!isset($existing[$login])) {
                $this->em->persist(new EditorMember($editor, $this->person($login), $origin));
            }
        }
    }

    /**
     * The members of an editor as shown: those found by the catalogue, unless an administrator said
     * they are not, and those an administrator declared.
     *
     * @return list<array{login: string, person: ?Person, why: string, decision: ?EditorMemberDecision, member: bool}> by login
     */
    public function shown(Editor $editor): array
    {
        $decisions = [];
        foreach ($this->em->getRepository(EditorMemberDecision::class)->findBy(['editorSlug' => $editor->getSlug()]) as $d) {
            $decisions[$d->getLogin()] = $d;
        }
        $out = [];
        foreach ($this->of($editor) as $m) {
            $login = (string) $m->getPerson()->getLogin();
            $period = null !== $m->getSince() ? ' — de '.$m->getSince()->format('m/Y').' à '.$m->getUntil()?->format('m/Y') : '';
            $out[$login] = ['login' => $login, 'person' => $m->getPerson(), 'why' => $m->getOriginLabel().$period, 'decision' => $decisions[$login] ?? null, 'member' => ($decisions[$login] ?? null)?->isMember() ?? true];
        }
        foreach ($decisions as $login => $d) {
            if (!isset($out[$login]) && $d->isMember()) {
                $out[$login] = ['login' => $login, 'person' => $this->persons->findOneBy(['login' => $login]), 'why' => 'déclaré par un administrateur', 'decision' => $d, 'member' => true];
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** An administrator decides; null gives the word back to the catalogue. */
    public function decide(Editor $editor, string $login, ?bool $member, ?User $by): void
    {
        $repo = $this->em->getRepository(EditorMemberDecision::class);
        $d = $repo->findOneBy(['editorSlug' => $editor->getSlug(), 'login' => mb_strtolower($login)]);
        if (null === $member) {
            null !== $d && $this->em->remove($d);

            return;
        }
        null !== $d ? $d->decide($member, $by) : $this->em->persist(new EditorMemberDecision($editor->getSlug(), $login, $member, $by));
    }

    /** A GitHub login as typed or pasted (@login, https://github.com/login) → the login, null when invalid. */
    public static function login(string $typed): ?string
    {
        if (!preg_match('#^(?:https?://(?:www\.)?github\.com/)?@?([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))/?(?:[?\#].*)?$#i', trim($typed), $m)) {
            return null;
        }

        return $m[1];
    }

    private function person(string $login): Person
    {
        return $this->people[$login] ??= $this->persons->resolve($login, $login);
    }
}
