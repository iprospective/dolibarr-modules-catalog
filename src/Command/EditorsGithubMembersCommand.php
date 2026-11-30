<?php

namespace App\Command;

use App\Editor\EditorMembers;
use App\Entity\Editor;
use App\Entity\EditorMember;
use App\Github\GithubClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The public members of the GitHub organisations of the editors (RM3995): members of the editor, even
 * when they publish nothing under their own account. A membership kept private on GitHub is not seen:
 * an administrator declares it on the editor page. Its owners themselves are not members.
 */
#[AsCommand(name: 'app:editors:github-members', description: 'Membres publics des organisations GitHub des éditeurs (comptes de leurs membres).')]
final class EditorsGithubMembersCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GithubClient $github, private readonly EditorMembers $members)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $editors = array_filter($this->em->getRepository(Editor::class)->findAll(), static fn (Editor $e) => [] !== $e->getGithubOwners());
        $io->progressStart(\count($editors));
        $found = 0;
        foreach ($editors as $editor) {
            $io->progressAdvance();
            $members = [];
            foreach ($editor->getGithubOwners() as $owner) {
                $members = [...$members, ...array_filter($this->github->publicMembers($owner), static fn ($l) => !\in_array(mb_strtolower($l), array_map('mb_strtolower', $editor->getGithubOwners()), true))];
            }
            $this->members->sync($editor, EditorMember::ORGANISATION, array_values(array_unique($members)));
            $found += \count($members);
        }
        $this->em->flush();
        $io->progressFinish();
        $io->success(sprintf('%d éditeur(s) lus, %d membre(s) public(s) trouvé(s).', \count($editors), $found));

        return Command::SUCCESS;
    }
}
