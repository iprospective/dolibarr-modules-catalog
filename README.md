# Catalogue des modules Dolibarr

Catalogue collaboratif des modules Dolibarr, pour **décider** : vaut-il le coup de créer un module, d'en proposer un, de faire évoluer un module existant ou de proposer la fonctionnalité au cœur ? On y voit ce qui existe, qui l'a fait, ce qui vaut quelque chose, ce qui a été proposé au cœur (et abandonné), ce qui est demandé et ce qui manque.

- En ligne : <https://dolimods.org/> (l'ancienne adresse y renvoie) — public ; seules l'accueil et les pages générales sont indexées par les moteurs de recherche.
- Code : <https://github.com/iprospective/dolibarr-modules-catalog> (miroir du GitLab iProspective).
- Licence : **GPL-3.0-or-later** (comme Dolibarr) — voir [`LICENSE`](LICENSE). Dolibarr® est une marque de l'association Dolibarr.
- Historique : [`CHANGELOG.md`](CHANGELOG.md) ; à venir : [`docs/ROADMAP.md`](docs/ROADMAP.md). Le menu **Aide** du site montre ces documents, le schéma de la base et la carte du code.

## Ce que fait l'outil

- **Modules** : tous les modules trouvés — Dolistore, GitHub (recherche, comptes d'éditeurs, forks à commits propres), autres forges (GitLab, Framagit, Codeberg, Gitea, Gogs, SourceForge, Packagist, forges d'éditeurs), boutiques WooCommerce, descripteurs locaux. Analyse statique des descripteurs : aucun code de module n'est jamais exécuté. Pour chaque module : ses sources (ce que chacune déclare), versions, compatibilité Dolibarr / PHP, prix, numéro (et conflits avec les plages réservées), dépendances, modules similaires (par les fonctionnalités couvertes, puis le texte), README et changelog du dépôt. Recherche par plusieurs fonctionnalités (toutes ou au moins une), chacune élargie à sa classe d'équivalence.
- **Qualité** : score sur 100 expliqué critère par critère (entretien, compatibilité, popularité, collaboration, bonnes pratiques Dolibarr du code, avis des membres, éditeur, transparence ; valeur neutre quand c'est inconnu) ; cycle de vie (actif, stable, en sommeil, abandonné, remplacé, intégré au cœur, retiré) ; avis et notes des membres.
- **Éditeurs et contributeurs** : regroupement des graphies d'un même éditeur, comptes au nom d'une société rattachés à leur éditeur et à leur personne, partenaires privilégiés Dolibarr, comptes et forges, note fondée sur leurs meilleurs modules et leur équipe (membres, contributeurs), critères de leurs modules agrégés (entretien, compatibilité, popularité, collaboration, bonnes pratiques, avis), activité, commits faits pour chaque éditeur (ses modules, ceux des autres, le cœur), membres avec leur période ; contributeurs = committers des dépôts de modules et auteurs du cœur (données publiques uniquement : les adresses qui signent les commits, publiques dans git, servent à rattacher chaque commit à la société pour laquelle il a été fait et ne sont montrées que masquées ; aucun téléphone).
- **Fonctionnalités** : référentiel curé, fonctionnalités déclarées (`docs/features.yml`), extraites des descriptions et des README, demandées dans les tickets et PR du cœur ; regroupées en **classes d'équivalence** (jugées, jamais déduites d'une chaîne de ressemblances) avec leurs relations ; rangées par domaine. Filtre « non implémentées ».
- **Analyse du code** (pipeline à étapes branchables, sans jamais exécuter le code) : hooks implémentés par chaque module et contextes où il les implémente (page ou traitement du cœur) et triggers du cœur auxquels il réagit, dans leurs propres tables ; reliés aux classes de fonctionnalités qu'ils servent (par leur rôle) ; **surface d'impact** : ce que le module touche dans Dolibarr, élément par élément (onglets, extrafields, menus, droits, tables du cœur, modèles de documents…), et ce qu'il y ajoute en propre (objets, tables, constantes, dictionnaires, widgets, tâches planifiées, API, pages publiques…), lu dans le descripteur, le code et les fichiers SQL ; bonnes pratiques Dolibarr vérifiées (voir l'audit du code ci-dessous), chaque défaut avec sa ligne.
- **Code des modules** : chaque dépôt gardé dans un miroir git local (tout l'historique des commits, le contenu des seuls fichiers demandés au dernier commit), mis à jour par ce qui a changé ; les forks rangés avec le dépôt dont ils viennent, chacun identifié, leur avance et leur retard calculés en local. Toutes les collectes qui lisent les dépôts y lisent. Les membres connectés consultent le code d'un module (fichiers, lecture, archive zip).
- **Compatibilité calculée et audit du code** : l'interface du cœur indexée version par version (fonctions, classes, traits, méthodes, fichiers) donne, pour chaque module, la plage de versions où ce qu'il utilise existe et ce qui la borne ; signatures refusées par PHP 8 à part. L'audit lit tout le code avec un analyseur PHP : valeurs de la requête suivies jusqu'au SQL, à l'affichage, aux inclusions ; règles Dolibarr ; pages publiques ; ce que PHP a retiré ou rendu obsolète ; librairies embarquées confrontées à la base de vulnérabilités OSV ; fichiers du cœur copiés ; langues ; activité. Notes par famille (sécurité, robustesse, compatibilité PHP, paquet, entretien), détail réservé aux membres.
- **Cœur de Dolibarr** : PR (mergées ou non) et tickets, reliés aux fonctionnalités ; graphe des dépendances entre ses modules, version par version, avec ce qui change d'une version à l'autre (Graphviz : paquet `graphviz` sur le serveur).
- **« Qui a travaillé sur… ? »** : on choisit des fonctionnalités, l'outil liste modules, PR, tickets, éditeurs et contributeurs à contacter (export CSV).
- **Communauté** : partenaires, devcamps (éditeurs et contributeurs présents), plages de numéros de modules réservées (wiki), forges explorées, sources de l'outil.
- **Pages générales** : à quoi sert l'outil, à propos, mentions légales, confidentialité, contact (formulaire envoyé par e-mail et gardé pour l'administration) ; pied de page avec les crédits et les liens de la communauté Dolibarr.
- **Listes** : un modèle unique — tri, filtres, pagination, colonnes à ajouter, plusieurs listes par page rechargées en AJAX.
- **Comptes** : consultation libre (sans compte : 30 pages du même type par minute et par adresse IP, liste blanche réglable) ; inscription avec confirmation par e-mail et activation par un administrateur (captcha « Dolibear », sans service tiers) pour déposer des avis.

## Pile

Symfony 8, PHP ≥ 8.4, PostgreSQL (16 en dev, 14 en production ; extension `pg_trgm`), Doctrine ORM, Twig, league/commonmark (affichage des README).

Assets sans Node : AssetMapper (modules JavaScript natifs, noms versionnés), Dart Sass via symfonycasts/sass-bundle, minification par sensiolabs/minify-bundle.

- `assets/styles/app.scss` assemble les modules de `assets/styles/modules/` (base, en-tête, listes, formulaires, qualité, dashboard, documentation, Dolibear, petits écrans) ;
- `assets/app.js` charge les modules de `assets/modules/` (menu, colonnes, listes en AJAX, modales) ; `assets/dolibear.js` n'est chargé que sur le dashboard ;
- en dev : `bin/console sass:build --watch` pendant qu'on modifie les styles ;
- en production, `deploy.sh` lance `sass:build` (CSS compressé) puis `asset-map:compile` (JS et CSS minifiés dans `public/assets/`).

## Démarrage

```bash
composer install
# .env.local :
#   DATABASE_URL="postgresql://<user>@localhost/<db>?host=/var/run/postgresql&serverVersion=16&charset=utf8"
#   GITHUB_TOKEN=…        (facultatif : collecte GitHub ; jamais commité)
#   RAW_DIR=var/raw       (magasin brut des fichiers lus dans les dépôts ; hors des versions en production)
#   CODE_DIR=var/code     (miroir git du code des modules ; hors des versions en production)
#   MAILER_DSN=native://default   MAILER_FROM=…   CONTACT_TO=…   (mails des comptes, formulaire de contact)
#   LEGAL_PUBLISHER, LEGAL_STATUS, LEGAL_IDS, LEGAL_ADDRESS, LEGAL_PHONE, LEGAL_EMAIL, LEGAL_DIRECTOR
#                         (éditeur du site, pour les mentions légales : jamais dans le dépôt)
bin/console doctrine:migrations:migrate -n
bin/console app:user:create <email> --admin --ask-password
bin/console app:features:import
```

## Données

Collectes (dans l'ordre habituel), toutes relançables et incrémentales autant que possible :

```bash
bin/console app:collect:dolistore        # fiches Dolistore (cache disque, âge maximal)
bin/console app:collect:github           # recherche GitHub, comptes d'éditeurs, forks
bin/console app:collect:forges           # GitLab, Gitea, Gogs, Codeberg… (config/catalog/forges.yaml)
bin/console app:collect:woocommerce      # boutiques d'éditeurs
bin/console app:collect:code             # code des modules : miroir git local de chaque dépôt (historique, contenu du dernier commit), mis à jour (CODE_DIR, défaut var/code)
bin/console app:collect:docs --workers=8 # README, changelog, code PHP et SQL des modules : seuls les dépôts dont le commit a changé
bin/console app:analyse:modules          # pipeline d'analyse : hooks, triggers, surface d'impact, bonnes pratiques du code
bin/console app:collect:downloads        # téléchargements publics (versions GitHub, SourceForge)
bin/console app:collect:media            # logos, avatars, captures d'écran (--no-dolistore : sans la galerie Dolistore, lente)
bin/console app:collect:community        # partenaires, plages de numéros (wiki)
bin/console app:collect:core-prs         # PR (et --kind=issue : tickets) du cœur
bin/console app:collect:contributors     # contributeurs : committers des modules, auteurs du cœur (--core-history : historique git du cœur)
bin/console app:contributors:email-accounts # compte GitHub de chaque adresse de commit
bin/console app:editors:commits          # commits faits pour chaque éditeur, membres et périodes
bin/console app:people:company-accounts  # comptes au nom d'une société : membres et même personne (suggestions ; --apply, --apply-links)
bin/console app:code:gitlab-copies       # copies privées des dépôts des modules et de leurs forks dans GitLab (GITLAB_URL, GITLAB_THIRDPARTY_GROUP, GITLAB_THIRDPARTY_TOKEN)
bin/console app:core:index               # interface du cœur de Dolibarr par version (fonctions, classes, méthodes, fichiers), depuis un clone local
bin/console app:core:modules-index       # modules du cœur et leurs dépendances par version (graphe du cœur), depuis le même clone
bin/console app:core:calls-index         # où le cœur appelle chaque hook, ouvre chaque contexte, déclenche chaque trigger (dernière version publiée)
bin/console app:repo:index [--refresh-refs]   # index DoliMods (/repo/index.json, si publié) : modules installables depuis leur dépôt git d'origine ; refait aussi par app:quality:compute
bin/console app:features:hooks-export <dir> ; bin/console app:features:hooks-import <dir>/result-hooks-*.json   # hooks/triggers ↔ classes de fonctionnalités (agents)
bin/console app:analyse:compat           # compatibilité calculée depuis le code et audit du code des modules (après app:core:index et app:collect:code)
bin/console app:quality:compute          # cycle de vie, scores, notes des éditeurs et contributeurs
```

Mise à jour de la production par lots (`push-data.sh` côté infra) : `app:data:export "libellé"` écrit le lot de ce qui a changé depuis le précédent dans `RAW_DIR/batches/`, `app:data:apply <dossier>` applique en prod les lots pas encore appliqués, chacun en une transaction.

Le miroir du code (`CODE_DIR`) est la source des collectes qui lisent les dépôts (documentation, code, descripteurs, contributeurs, images des README) : chaque dépôt y est un clone git partiel, avec tout son historique de commits mais le contenu des seuls fichiers demandés au dernier commit ; une mise à jour ne télécharge que ce qui a changé. Seuls l'historique du cœur de Dolibarr et la recherche de secrets (qui lit le contenu de tout l'historique) clonent encore à part.

Le magasin brut (`RAW_DIR`) garde les fichiers lus avec leur commit : `app:collect:docs --offline` retraite sans réseau. Les images (`RAW_DIR/media`) y sont gardées réencodées et nommées par leur contenu ; aucune n'est chargée chez un tiers par le navigateur des visiteurs. Les étapes confiées à des agents (classement, extraction et regroupement des fonctionnalités, domaines), les instantanés et la restauration sont décrits dans [`docs/DATA.md`](docs/DATA.md) ; les consignes données aux agents dans [`docs/agents/`](docs/agents/). Les données ne sont jamais dans git.

## Cache

Les pages du menu principal sont gardées en cache sous une clé qui contient la version des tables qu'elles affichent (table `cache_stamp`, mise à jour à chaque écriture et à la fin des commandes `app:*`) : une page n'est recalculée que si ses données ont changé. Après un rechargement de données par SQL : `bin/console app:cache:touch`.

## Tests

```bash
bin/console --env=test doctrine:database:create --if-not-exists
bin/phpunit
```

Les tests recréent leur schéma ; fixtures fictives uniquement (aucune donnée réelle de module, d'éditeur ou de personne).

## Contribuer

Une branche par ticket, une merge request vers `dev`, puis `dev` → `main` pour la production. Chaque évolution notable met à jour ce README si elle change ce que fait l'outil ou comment on s'en sert, et ajoute une ligne au [`CHANGELOG.md`](CHANGELOG.md) (sous « Non publié », déplacée sous la date de la mise en production).
