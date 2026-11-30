<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** An editor was at a DevCamp (RM4007): named on its page of the wiki, or one of its members was. */
#[ORM\Entity]
#[ORM\Table(name: 'devcamp_editor')]
#[ORM\UniqueConstraint(columns: ['devcamp_id', 'editor_id'])]
class DevcampEditor
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Devcamp::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Devcamp $devcamp,
        #[ORM\ManyToOne(targetEntity: Editor::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Editor $editor,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getDevcamp(): Devcamp { return $this->devcamp; }
    public function getEditor(): Editor { return $this->editor; }
}
