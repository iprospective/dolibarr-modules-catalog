<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One thing a module brings into Dolibarr or touches in it (RM4008, its « surface d'impact »): a menu,
 * a tab, a constant, an extrafield, a right, a table, an object… with the element of the core it
 * touches (App\Dolibarr\CoreElements, null: its own) and the file that shows it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'module_impact')]
#[ORM\UniqueConstraint(columns: ['module_id', 'kind', 'name'])]
#[ORM\Index(columns: ['kind', 'element'])]
class ModuleImpact
{
    /**
     * kind => [label, what it does to Dolibarr: adds, changes, uses]. The order is the one shown.
     */
    public const KINDS = [
        'object' => ['Objet', 'ajoute'],
        'table' => ['Table créée', 'ajoute'],
        'core_alter' => ['Table du cœur modifiée', 'modifie'],
        'core_insert' => ['Données écrites dans une table du cœur', 'modifie'],
        'extrafield' => ['Extrafield', 'ajoute'],
        'tab' => ['Onglet', 'ajoute'],
        'tab_removed' => ['Onglet retiré', 'modifie'],
        'menu_top' => ['Menu principal', 'ajoute'],
        'menu' => ['Entrée de menu', 'ajoute'],
        'const' => ['Constante', 'ajoute'],
        'core_const' => ['Constante du cœur', 'modifie'],
        'dictionary' => ['Dictionnaire', 'ajoute'],
        'right' => ['Droit déclaré', 'ajoute'],
        'right_used' => ['Droit du cœur vérifié', 'utilise'],
        'box' => ['Widget', 'ajoute'],
        'cron' => ['Tâche planifiée', 'ajoute'],
        'export' => ['Export', 'ajoute'],
        'import' => ['Import', 'ajoute'],
        'pdf_model' => ['Modèle de document', 'ajoute'],
        'numbering' => ['Modèle de numérotation', 'ajoute'],
        'substitution' => ['Variables de substitution', 'ajoute'],
        'tpl' => ['Template du cœur surchargé', 'remplace'],
        'css' => ['Feuille de style chargée partout', 'modifie'],
        'js' => ['Script chargé partout', 'modifie'],
        'api' => ['API REST', 'ajoute'],
        'public_page' => ['Page publique', 'ajoute'],
        'module_part' => ['Autre déclaration au cœur', 'ajoute'],
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $element = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $detail = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $evidence = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Module::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Module $module,
        #[ORM\Column(length: 20)]
        private string $kind,
        #[ORM\Column(length: 200)]
        private string $name,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getKind(): string { return $this->kind; }
    public function getName(): string { return $this->name; }
    public function getElement(): ?string { return $this->element; }
    public function getDetail(): ?array { return $this->detail; }
    public function getEvidence(): ?string { return $this->evidence; }
}
