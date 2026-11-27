# Doli Modules Catalog

Catalogue collaboratif des modules Dolibarr : référentiel de **fonctionnalités**, **couverture** (quel module, le cœur ou une PR implémente quoi), **demande** (besoins, votes) et **propositions** (nouveau module, mise à jour, proposition au cœur). La vue centrale est celle des **écarts** : les fonctionnalités importantes et demandées qui ne sont pas ou mal couvertes — pour décider s'il vaut le coup de créer, proposer ou mettre à jour un module.

Chaque module est supervisé par un partenaire Dolibarr ; l'inscription des contributeurs est libre.

## Pile

Symfony 8, PHP ≥ 8.4, PostgreSQL 16, Twig, Doctrine ORM.

Licence : GPL-3.0-or-later (voir `LICENSE`).

## Démarrage

```bash
composer install
# .env.local : DATABASE_URL="postgresql://<user>@/<db>?host=/var/run/postgresql&serverVersion=16&charset=utf8"
bin/console doctrine:migrations:migrate
bin/console app:user:create <email> --admin
bin/console app:collect:descriptors <dossier-de-modules>...
```

## Tests

```bash
bin/console --env=test doctrine:database:create --if-not-exists
bin/console --env=test doctrine:migrations:migrate -n
bin/phpunit
```
