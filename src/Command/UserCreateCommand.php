<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Creates (or updates) a user. The password is never passed as an argument
 * (it would land in the shell history): it is asked interactively, or read
 * from STDIN with --password-stdin. Without a password the account exists but
 * cannot log in until `app:user:password` is run.
 */
#[AsCommand(name: 'app:user:create', description: 'Crée ou met à jour un compte (rôle admin avec --admin).')]
final class UserCreateCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED)
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Nom affiché')
            ->addOption('admin', null, InputOption::VALUE_NONE, 'Donner le rôle administrateur')
            ->addOption('shared', null, InputOption::VALUE_NONE, 'Compte commun : ni réglages ni mot de passe modifiables depuis le site')
            ->addOption('not-shared', null, InputOption::VALUE_NONE, 'Ce n\'est plus un compte commun')
            ->addOption('ask-password', null, InputOption::VALUE_NONE, 'Demander le mot de passe (saisie masquée)')
            ->addOption('password-stdin', null, InputOption::VALUE_NONE, 'Lire le mot de passe sur l\'entrée standard');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = (string) $input->getArgument('email');
        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $io->error('Adresse e-mail invalide.');

            return Command::INVALID;
        }

        $user = $this->users->findOneByEmail($email);
        $created = null === $user;
        if ($created) {
            $user = new User($email, $input->getOption('name') ?? strstr($email, '@', true));
            $this->em->persist($user);
        } elseif (null !== $input->getOption('name')) {
            $user->setDisplayName($input->getOption('name'));
        }
        if ($input->getOption('admin')) {
            $user->setRoles([...$user->getRoles(), 'ROLE_ADMIN']);
        }

        if ($input->getOption('shared')) {
            if ($user->isAdmin()) {
                $io->error('Un administrateur ne peut pas être un compte commun.');

                return Command::FAILURE;
            }
            $user->setShared(true);
        } elseif ($input->getOption('not-shared')) {
            $user->setShared(false);
        }

        $password = null;
        if ($input->getOption('password-stdin')) {
            $password = rtrim((string) stream_get_contents(STDIN), "\r\n");
        } elseif ($input->getOption('ask-password')) {
            $password = (string) $io->askHidden('Mot de passe');
            if ($password !== (string) $io->askHidden('Confirmation')) {
                $io->error('Les mots de passe ne correspondent pas.');

                return Command::FAILURE;
            }
        }
        if (null !== $password) {
            if (mb_strlen($password) < 12) {
                $io->error('Mot de passe trop court (12 caractères minimum).');

                return Command::FAILURE;
            }
            $user->setPassword($this->hasher->hashPassword($user, $password));
        }

        $this->em->flush();
        $io->success(sprintf('%s %s%s%s.', $created ? 'Compte créé :' : 'Compte mis à jour :', $user->getEmail(),
            ($user->isAdmin() ? ' (admin)' : '').($user->isShared() ? ' (compte commun)' : ''),
            $user->hasPassword() ? '' : ' — sans mot de passe : lancer app:user:create '.$user->getEmail().' --ask-password'));

        return Command::SUCCESS;
    }
}
