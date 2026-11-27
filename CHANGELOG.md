# Changelog

Toutes les évolutions notables. Format inspiré de [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/). Les numéros RM renvoient aux tickets du projet.

## [Non publié]

### Ajouté
- **RM3887** — Détection des secrets publiés dans les dépôts GitHub des modules (`app:security:scan-secrets` : historique complet, référence des valeurs livrées par Dolibarr lui-même, valeurs jamais conservées en clair) et procédure de signalement aux éditeurs (`docs/SECURITY-SCAN.md`).
- **RM3884** (suite) — Filtres et tri par colonne sur les fonctionnalités (classes), les éditeurs et le cœur (PR mergées comprises) ; dépendances accessibles depuis leur liste ; menu « Dashboard » ; modale de suggestions sur « Qui a travaillé sur… ? » ; modules gratuits du Dolistore reconnus.
- **RM3884** — Tri par colonne et filtres sous les en-têtes (modules, fonctionnalités, intervenants) ; filtre « implémentée oui / non » ; fonctionnalités « demandées » créées depuis les PR et tickets du cœur ; page « Qui a travaillé sur… ? » (sélection de fonctionnalités, modules / PR / tickets / éditeurs / intervenants, export CSV) ; intervenants (committers des dépôts de modules par historique git, auteurs du cœur), pages et section sur la fiche éditeur ; page d'accueil avec indicateurs ; collecte des PR mergées du cœur ; instantanés datés des données (`app:snapshot:export`) ; documentation des données (`docs/DATA.md`) et des consignes d'agents (`docs/agents/`).
- **RM3868** — Regroupement des fonctionnalités : similarité textuelle (degré, affiché, ne décide rien) et classes d'équivalence jugées bloc par bloc, chaque formulation rattachée directement au représentant de sa classe ; relations entre classes (nouveau type « recoupe ») ; page des classes, fiche enrichie.
- **RM3878** — Collecte des tickets du cœur et du corps des PR (citations, 👍) ; liens fonctionnalité ↔ PR / ticket ; pages par PR / ticket ; extraction des fonctionnalités décrites par chaque module (origine « extraite »).
- **RM3865** — Collecteurs Dolistore (crawl poli, cache, reprise), GitHub (recherche + clone partiel), PR non mergées du cœur, boutiques WooCommerce (Dolibiz) ; dédoublonnage des fiches ; similarité entre modules ; référentiel de fonctionnalités (3 domaines pilotes) et classement des modules ; fiches éditeurs (regroupement des graphies, enrichissement) ; fiches fonctionnalités et dépendances entre fonctionnalités ; sources de chaque module ; pagination 10 à 1 000 par page.
- **RM3864** — Socle : modèle de données, inventaire des modules par analyse statique des descripteurs, import des `docs/features.yml`, pages modules / dépendances / fonctionnalités, connexion par formulaire, licence GPL-3.0-or-later.

### Corrigé
- Liste des modules en erreur 500 quand une clé de module contenait un tiret (`dolistore-<id>`).
- Collecte GitHub interrompue par un numéro de module hors bornes.
- Fiche d'une classe en erreur 500 avec la relation « recoupe ».
- Doublon de contribution quand un module est connu par deux dépôts.
