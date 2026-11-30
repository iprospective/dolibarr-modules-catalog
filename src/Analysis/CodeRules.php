<?php

namespace App\Analysis;

/**
 * The good practices of Dolibarr checked in the code of the modules (RM3986), read as text: what each
 * rule asks, and why. A rule is met when no place breaks it; it does not apply to a module with
 * nothing it looks at (no form, no hook…).
 */
final class CodeRules
{
    /** rule => [label, what is checked, weight] */
    public const RULES = [
        'superglobals' => ['Paramètres lus par GETPOST', 'Les paramètres de la requête passent par GETPOST()/GETPOSTINT(), qui les filtrent, et non par $_GET, $_POST ou $_REQUEST.', 3],
        'sql_escape' => ['Valeurs échappées dans le SQL (à vérifier)', 'Une valeur placée entre guillemets dans une requête passe par $db->escape() au moment où elle y entre : pas de « \'".$var."\' » brut. La variable a pu être échappée plus haut : chaque cas est à vérifier.', 2],
        'csrf' => ['Jeton anti-CSRF dans les formulaires', 'Chaque formulaire envoyé en POST porte le jeton de session (newToken()).', 2],
        'rights' => ['Droits vérifiés dans les pages', 'Chaque page qui charge Dolibarr vérifie les droits de l\'utilisateur (restrictedArea(), accessforbidden(), $user->hasRight()…).', 3],
        'hooks_return' => ['Hooks qui renvoient une valeur', 'Chaque méthode de hook renvoie un entier (0 : poursuivre, 1 : remplacer, -1 : erreur) : le cœur s\'en sert.', 2],
        'triggers_return' => ['Triggers qui renvoient un entier', 'runTrigger() renvoie un entier (0 : rien fait, 1 : fait, -1 : erreur) sur chaque chemin.', 2],
        'langs' => ['Traductions chargées', 'Un module qui traduit ses textes ($langs->trans()) charge ses fichiers de langue ($langs->load()/loadLangs()).', 1],
        'debug' => ['Pas de code de mise au point', 'Pas de var_dump(), ni de print_r() affiché, oubliés dans le code.', 1],
        'menus_rights' => ['Menus protégés par un droit', 'Chaque entrée de menu déclarée dit quel droit la montre (perms) : pas de « 1 », qui la montre à tous les utilisateurs.', 1],
        'builder_leftovers' => ['Modèle du ModuleBuilder adapté', 'Les menus, onglets et droits du descripteur ne gardent rien du modèle du ModuleBuilder (mymodule, myobject, level1->level2).', 1],
        'core_tables' => ['Tables du cœur non modifiées', 'Le module n\'ajoute, ne supprime ni ne change de colonne dans les tables du cœur (ALTER TABLE) : il passe par les extrafields ou par ses propres tables.', 2],
        'dangerous' => ['Pas d\'exécution de code ou de commandes', 'Pas d\'eval(), exec(), shell_exec(), system(), passthru() ni popen().', 3],
    ];

    /**
     * The share of the weight of the rules that apply which are met, 0-100 (null: none applies).
     *
     * @param array<string, array{ok: int, ko: int}> $checks
     */
    public static function score(array $checks): ?int
    {
        $total = $met = 0;
        foreach (self::RULES as $rule => [, , $weight]) {
            if (!isset($checks[$rule]) || 0 === $checks[$rule]['ok'] + $checks[$rule]['ko']) {
                continue;
            }
            $total += $weight;
            if (0 === $checks[$rule]['ko']) {
                $met += $weight;
            }
        }

        return $total > 0 ? (int) round(100 * $met / $total) : null;
    }
}
