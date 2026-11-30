# Roadmap

Où en est l'outil et ce qui vient. Ce qui est livré est détaillé dans le [`CHANGELOG.md`](../CHANGELOG.md).

## Livré

- **V0 — socle** : application Symfony, inventaire des modules locaux depuis leur descripteur.
- **V1 — collecte et référentiel** : collecteurs rejouables (Dolistore, puis son API ; GitHub ; autres forges ; boutiques WooCommerce), README et changelog des dépôts, PR et tickets du cœur reliés aux fonctionnalités, référentiel de fonctionnalités en classes d'équivalence, « Qui a travaillé sur… ? ».
- **Qualité** : score sur 100 expliqué, cycle de vie, avis des membres, versions de Dolibarr prises en charge (minimum → maximum, avec la source de l'information).
- **Éditeurs et contributeurs** : regroupement des graphies et des comptes d'une même personne, partenaires privilégiés, images gardées chez nous.
- **Comptes** : inscription avec confirmation par e-mail et activation, captcha sans service tiers.
- **Production** : mise à jour par lots de données, cache par version des tables.

## En cours

- **Personnes et comptes** : revendication d'un compte par un code publié, fusion d'un ancien compte resté sans réponse, propositions de rapprochement à l'administrateur.
- **Fonctionnalités déduites des hooks et triggers** : relier un module aux fonctionnalités qu'il touche d'après les hooks et triggers qu'il implémente, en gardant l'origine du lien (hook, trigger, documentation, analyse du code).

## V2 — participation

- Vue « écarts » : les fonctionnalités importantes non ou mal couvertes.
- Besoins (votes) et propositions déposés par les contributeurs inscrits ; fiche d'une proposition avec l'existant concurrent et l'écart couvert.
- Partenaire Dolibarr superviseur de chaque module (ou « orphelin »), qui instruit les propositions de mise à jour.
- **Analyse qualité du code** : hooks bien construits (ils retournent une valeur), bonnes pratiques Dolibarr vérifiables par lecture du code.

## V3 — ouverture

- API pour les échanges entre un éditeur et le catalogue (une première brique existe : `POST /api/v1/statistiques`, chiffres privés d'un éditeur par jeton).
- Publication par les éditeurs de leur `features.yml` (format commun de description des fonctionnalités d'un module, étendu).
