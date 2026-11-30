# Roadmap

Où en est l'outil et ce qui vient. Ce qui est livré est détaillé dans le [`CHANGELOG.md`](../CHANGELOG.md).

## Livré

- **V0 — socle** : application Symfony, inventaire des modules locaux depuis leur descripteur.
- **V1 — collecte et référentiel** : collecteurs rejouables (Dolistore, puis son API ; GitHub ; autres forges ; boutiques WooCommerce), README et changelog des dépôts, PR et tickets du cœur reliés aux fonctionnalités, référentiel de fonctionnalités en classes d'équivalence, « Qui a travaillé sur… ? ».
- **Qualité** : score sur 100 expliqué, cycle de vie, avis des membres, versions de Dolibarr prises en charge (minimum → maximum, avec la source de l'information).
- **Éditeurs et contributeurs** : regroupement des graphies et des comptes d'une même personne, partenaires privilégiés, images gardées chez nous.
- **Comptes** : inscription avec confirmation par e-mail et activation, captcha sans service tiers.
- **Production** : mise à jour par lots de données, cache par version des tables, limite de consultation sans compte.
- **Analyse du code** : pipeline à étapes branchables ; hooks (avec leurs contextes) et triggers de chaque module dans leurs propres tables, reliés aux classes de fonctionnalités ; bonnes pratiques Dolibarr vérifiées, chaque défaut avec sa ligne.
- **Surface d'impact des modules** : ce que chaque module touche dans Dolibarr (objets, menus, onglets, constantes, extrafields, droits, tables, templates…), élément par élément ; règles de qualité qui en découlent ; bonnes pratiques Dolibarr comptées dans le score.
- **Contribution des éditeurs** : commits faits pour chaque éditeur sur ses modules, ceux des autres et le cœur, chaque commit rattaché à une société (adresse, compte, période) ; membres et périodes ; collaboration dans le score des modules, équipe dans la note des éditeurs ; critères des modules agrégés par éditeur ; téléchargements publics.

## En cours

- **Classes d'équivalence pour toutes les fonctionnalités** : nouveau tour de regroupement, y compris des fonctionnalités extraites des descriptions et README des modules.
- **Contribution au cœur dans la note des éditeurs** : les commits faits pour eux dans Dolibarr, une fois les chiffres réels relus.
- **Personnes et comptes** : revendication d'un compte par un code publié, fusion d'un ancien compte resté sans réponse, propositions de rapprochement à l'administrateur.

## V2 — participation

- Vue « écarts » : les fonctionnalités importantes non ou mal couvertes.
- Besoins (votes) et propositions déposés par les contributeurs inscrits ; fiche d'une proposition avec l'existant concurrent et l'écart couvert.
- **Comptes** : création d'un compte par GitHub, GitLab, Google, OpenID Connect ou un SSO d'entreprise, en plus de l'inscription par e-mail.
- **Abonnements et notifications** pour les membres inscrits : nouveau module sur un thème, module qui implémente une fonctionnalité, nouveaux modules d'un éditeur, nouvelle PR ou nouveau ticket du cœur sur une fonctionnalité, évolution d'une PR ou d'un ticket suivi ; « j'aime » sur un éditeur ou un module. Notifications dans l'outil et par e-mail, au choix.
- Partenaire Dolibarr superviseur de chaque module (ou « orphelin »), qui instruit les propositions de mise à jour.
- **Analyse du code** : d'autres règles tirées de la surface d'impact (constantes préfixées, CSS/JS chargés partout, pages publiques et API protégées) ; d'autres étapes (fiches des boutiques, descripteurs, tests).

## V3 — ouverture

- API pour les échanges entre un éditeur et le catalogue (une première brique existe : `POST /api/v1/statistiques`, chiffres privés d'un éditeur par jeton).
- Publication par les éditeurs de leur `features.yml` (format commun de description des fonctionnalités d'un module, étendu).
