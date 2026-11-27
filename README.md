# Doli Modules Catalog

Catalogue collaboratif des modules Dolibarr, pour **décider** : vaut-il le coup de créer un module, d'en proposer un, de faire évoluer un module existant ou de proposer la fonctionnalité au cœur ? On y voit ce qui existe, qui l'a fait, ce qui a été proposé au cœur (et abandonné), ce qui est demandé et ce qui manque.

Licence : **GPL-3.0-or-later** (comme Dolibarr) — voir [`LICENSE`](LICENSE).

## Ce que fait l'outil

- **Modules** : inventaire de tous les modules trouvés — descripteurs locaux (analyse statique, aucun code de module exécuté), Dolistore, GitHub, boutiques d'éditeurs (WooCommerce) ; sources de chaque module, versions, compatibilité Dolibarr/PHP, prix, dépendances, modules similaires. Tri et filtres par colonne.
- **Éditeurs** : regroupement des graphies d'un même éditeur, site, pays, comptes GitHub, présentation, spécialités, chiffres, intervenants.
- **Fonctionnalités** : un référentiel curé, les fonctionnalités déclarées par les modules (`docs/features.yml`), celles extraites des descriptions, celles demandées dans les tickets et PR du cœur ; regroupées en **classes d'équivalence** (jugées, jamais déduites d'une chaîne de ressemblances), avec leurs relations (inclut, dépend de, alternative à, recoupe) et un degré de similarité textuelle affiché à part. Filtre « non implémentées ».
- **Cœur de Dolibarr** : PR non mergées et mergées, tickets (description, citations, 👍), reliés aux fonctionnalités.
- **Intervenants** : committers des dépôts de modules et auteurs du cœur, rattachés aux éditeurs (données publiques uniquement, aucun e-mail).
- **« Qui a travaillé sur… ? »** : on choisit des fonctionnalités, l'outil liste modules, PR, tickets, éditeurs et intervenants à contacter (export CSV).
- **Page d'accueil** : indicateurs, fonctionnalités les plus demandées sans module, capacités les plus répandues.

## Pile

Symfony 8, PHP ≥ 8.4, PostgreSQL 16, Twig, Doctrine ORM.

## Démarrage

```bash
composer install
# .env.local : DATABASE_URL="postgresql://<user>@localhost/<db>?host=/var/run/postgresql&serverVersion=16&charset=utf8"
bin/console doctrine:migrations:migrate -n
bin/console app:user:create <email> --admin --ask-password
bin/console app:features:import
```

Collectes, étapes à agents, instantanés et restauration : [`docs/DATA.md`](docs/DATA.md). Consignes données aux agents : [`docs/agents/`](docs/agents/). Historique : [`CHANGELOG.md`](CHANGELOG.md).

## Tests

```bash
bin/console --env=test doctrine:database:create --if-not-exists
bin/phpunit
```

Les tests recréent leur schéma ; fixtures fictives uniquement (aucune donnée réelle de module, d'éditeur ou de personne).
