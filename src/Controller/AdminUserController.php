<?php

namespace App\Controller;

use App\Account\AccountMailer;
use App\Account\AppSettings;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Administration of the accounts (activation of the sign-ups, groups) and of the configuration of the tool. */
#[IsGranted('ROLE_ADMIN')]
final class AdminUserController extends AbstractController
{
    public const STATUSES = [
        User::STATUS_PENDING => 'À activer',
        User::STATUS_UNVERIFIED => 'E-mail non confirmé',
        User::STATUS_ACTIVE => 'Actifs',
        User::STATUS_DISABLED => 'Désactivés',
    ];

    #[Route('/admin/comptes', name: 'admin_users', methods: ['GET'])]
    public function index(Request $request, UserRepository $users): Response
    {
        $counts = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($users->findAll() as $u) {
            ++$counts[$u->getStatus()];
        }
        $status = $request->query->getString('status', $counts[User::STATUS_PENDING] > 0 ? User::STATUS_PENDING : User::STATUS_ACTIVE);
        $status = isset(self::STATUSES[$status]) ? $status : User::STATUS_ACTIVE;

        $list = \App\ListView\ArrayList::build($request, null, $users->findBy(['status' => $status], ['createdAt' => 'DESC']), [
            'account' => static fn (User $u) => $u->getDisplayName().' '.$u->getEmail(),
            'registered' => static fn (User $u) => $u->getRegisteredAt()?->format('Y-m-d H:i'),
            'verified' => static fn (User $u) => $u->getEmailVerifiedAt()?->format('Y-m-d H:i'),
            'group' => static fn (User $u) => [$u->getGroup()],
            'shared' => static fn (User $u) => [$u->isShared() ? 'yes' : 'no'],
            'created' => static fn (User $u) => $u->getCreatedAt()->format('Y-m-d H:i'),
        ], 'created', 'desc') + ['columns' => [
            new \App\ListView\Column('account', 'Compte', true, \App\ListView\Column::text('account', 'nom ou e-mail…')),
            new \App\ListView\Column('registered', 'Inscription', true, \App\ListView\Column::select('shared', ['yes' => 'comptes communs', 'no' => 'comptes personnels']), 'nowrap'),
            new \App\ListView\Column('verified', 'E-mail confirmé', true, null, 'nowrap'),
            new \App\ListView\Column('group', 'Groupe', true, \App\ListView\Column::select('group', User::GROUPS)),
            new \App\ListView\Column('actions', 'Actions', false, null, 'nowrap'),
            new \App\ListView\Column('created', 'Créé le', true, null, 'nowrap', true),
        ]];

        return $this->render('admin/users.html.twig', [
            'list' => $list,
            'status' => $status,
            'statuses' => self::STATUSES,
            'counts' => $counts,
            'groups' => User::GROUPS,
        ]);
    }

    #[Route('/admin/comptes/{id}', name: 'admin_user_update', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function update(User $account, Request $request, EntityManagerInterface $em, AccountMailer $mailer): Response
    {
        $back = $this->redirectToRoute('admin_users', ['status' => $request->request->getString('back', $account->getStatus())]);
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Formulaire expiré, recommence.');

            return $back;
        }
        $self = $account === $this->getUser();
        $group = $request->request->getString('group');
        switch ($request->request->getString('action')) {
            case 'activate':
                $wasActive = $account->isActive();
                $account->setStatus(User::STATUS_ACTIVE);
                if (isset(User::GROUPS[$group])) {
                    $account->setGroup($group);
                }
                $em->flush();
                if (!$wasActive) {
                    $mailer->sendActivated($account);
                }
                $this->addFlash('success', sprintf('%s est activé (%s).', $account->getDisplayName(), User::GROUPS[$account->getGroup()]));
                break;
            case 'disable':
                if ($self) {
                    $this->addFlash('error', 'Tu ne peux pas désactiver ton propre compte.');
                    break;
                }
                $account->setStatus(User::STATUS_DISABLED);
                $em->flush();
                $this->addFlash('success', sprintf('%s est désactivé.', $account->getDisplayName()));
                break;
            case 'shared':
            case 'not_shared':
                if ($account->isAdmin()) {
                    $this->addFlash('error', 'Un administrateur ne peut pas être un compte commun.');
                    break;
                }
                $account->setShared('shared' === $request->request->getString('action'));
                $em->flush();
                $this->addFlash('success', sprintf('%s : %s.', $account->getDisplayName(), $account->isShared() ? 'compte commun' : 'compte personnel'));
                break;
            case 'group':
                if ('ROLE_ADMIN' === $group && $account->isShared()) {
                    $this->addFlash('error', 'Un compte commun ne peut pas être administrateur.');
                    break;
                }
                if ($self && 'ROLE_ADMIN' !== $group) {
                    $this->addFlash('error', 'Tu ne peux pas te retirer toi-même du groupe des administrateurs.');
                    break;
                }
                if (isset(User::GROUPS[$group])) {
                    $account->setGroup($group);
                    $em->flush();
                    $this->addFlash('success', sprintf('%s : groupe %s.', $account->getDisplayName(), User::GROUPS[$group]));
                }
                break;
        }

        return $back;
    }

    /** RM3975: the scores again — a new sum of the stored elements, or a full computation. */
    #[Route('/admin/notes/recalcul', name: 'admin_scores_recalculate', methods: ['POST'])]
    public function recalculate(Request $request, \App\Quality\ScoreRecalculator $recalculator, \Symfony\Component\HttpKernel\KernelInterface $kernel): Response
    {
        if (!$this->isCsrfTokenValid('recalculate', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Formulaire expiré, recommence.');
        } elseif ('full' === $request->request->getString('mode')) {
            $start = microtime(true);
            $app = new \Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
            $app->setAutoExit(false);
            $out = new \Symfony\Component\Console\Output\BufferedOutput();
            $code = $app->run(new \Symfony\Component\Console\Input\ArrayInput(['command' => 'app:quality:compute', '--no-ansi' => true]), $out);
            0 === $code
                ? $this->addFlash('success', sprintf('Recalcul complet fait en %.1f s : éléments, notes, cycles de vie et activités.', microtime(true) - $start))
                : $this->addFlash('error', 'Le recalcul complet a échoué : '.mb_substr(trim($out->fetch()), -300));
        } else {
            $r = $recalculator->resum();
            $this->addFlash('success', sprintf('Somme refaite : %d module(s), %d note(s) changée(s), en %s s.', $r['modules'], $r['changed'], $r['seconds']));
        }

        return $this->redirectToRoute('admin_settings', ['onglet' => 'qualite']);
    }

    #[Route('/admin/configuration', name: 'admin_settings', methods: ['GET', 'POST'])]
    public function settings(Request $request, AppSettings $settings, \App\Quality\ScoreRecalculator $recalculator): Response
    {
        $tab = $request->query->getString('onglet', 'comptes');
        if (!isset(AppSettings::TABS[$tab])) {
            $tab = 'comptes';
        }
        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
                $changed = $settings->save($request->request->all('s'), $this->getUser() instanceof User ? $this->getUser() : null, AppSettings::tabSettings($tab));
                $this->addFlash('success', [] === $changed ? 'Aucun changement.' : 'Configuration enregistrée : '.implode(', ', array_map(static fn ($n) => AppSettings::DEFINITIONS[$n][0], $changed)).'.');
                // new weights: a new sum of the stored elements (RM3975)
                if ([] !== array_filter($changed, static fn ($n) => str_starts_with($n, 'weight_'))) {
                    $settings->load();
                    $r = $recalculator->resum();
                    $this->addFlash('success', sprintf('Notes recalculées avec les nouveaux poids : %d note(s) de module changée(s), en %s s.', $r['changed'], $r['seconds']));
                }
            } else {
                $this->addFlash('error', 'Formulaire expiré, recommence.');
            }

            return $this->redirectToRoute('admin_settings', ['onglet' => $tab]);
        }

        return $this->render('admin/settings.html.twig', [
            'tabs' => AppSettings::TABS,
            'tab' => $tab,
            'definitions' => AppSettings::DEFINITIONS,
            'values' => $settings->all(),
            'groups' => array_diff_key(User::GROUPS, ['ROLE_ADMIN' => true]),
        ]);
    }
}
