# Données du catalogue : où elles sont, comment les retrouver, comment tout rejouer

Rien de ce qui a été collecté ou produit (par les collecteurs ou par les agents) ne doit dépendre d'un dossier temporaire ou du dossier de travail du code. Tout est rangé, daté, dans un dossier durable **hors du dépôt** (ce sont des données, pas du code), noté `<DATA_DIR>` ci-dessous — à choisir sur un disque sauvegardé :

```
<DATA_DIR>/                  (sauvegardé)
├── db/                      pg_dump -Fc datés de la base (restauration complète)
├── snapshots/<date_heure>/  instantanés JSONL.gz par jeu de données + manifest.json
├── agents/<date>/<étape>/   lots exportés, résultats des agents, scripts annexes des agents
├── collect/                 caches bruts des collecteurs + journaux des passages
└── security/<passage>/      secrets publiés dans les dépôts de modules (masqués, 0700) — voir SECURITY-SCAN.md
```

## Ce qu'on garde, et sous quelle forme

- **Les données qui nous intéressent**, pas les pages web : l'instantané (`app:snapshot:export`) écrit un fichier par jeu de données — modules et ce que chaque source en a dit (`module_sources.payload` : fiche Dolistore analysée, dépôt GitHub, boutique), versions, dépendances, éditeurs, fonctionnalités, classes et relations, couvertures, PR et tickets du cœur (titre, étiquettes, description, citations, 👍), liens fonctionnalité ↔ cœur, intervenants et contributions, similarités. Chaque instantané est daté (dossier `YYYY-MM-DD_HHMM`, heure UTC) et porte un `manifest.json` (date, commit du code, nombre de lignes).
- **La base entière**, en dump PostgreSQL daté (`db/`), pour une restauration exacte.
- **Les entrées et sorties des agents** : chaque lot exporté et chaque résultat, tels quels (`agents/<date>/<étape>/`), avec les petits scripts qu'un agent a pu écrire pour produire son fichier. Les **consignes** données aux agents sont versionnées dans le dépôt : [`docs/agents/`](agents/).
- **Les caches bruts des collecteurs** (`collect/`) : réponses JSON des boutiques WooCommerce (petites, gardées). Les pages HTML du Dolistore y sont encore (46 Mo, ~2 157 pages) : elles ne servent qu'à reprendre un crawl interrompu ou à ré-analyser une page ; les données utiles sont dans l'instantané (`module_sources` type `dolistore`). Leur suppression est à décider (elle empêcherait de ré-analyser une fiche sans la re-télécharger).

## Passages réalisés (2026-11-27, heures UTC)

| Collecte | Quand | Volume |
|---|---|---|
| Descripteurs locaux (`app:collect:descriptors`) | 12:36 | 183 descripteurs (86 externes + 96 cœur 22.0.0-beta) |
| Boutique Dolibiz (`app:collect:woocommerce --site dolibiz`) | 13:42 | 55 produits |
| GitHub, dépôts de modules (`app:collect:github`) | 13:46 → 14:02 | 988 dépôts lus, 675 descripteurs |
| Dolistore (`app:collect:dolistore`) | 14:02 → 14:36 (reprise après plantage) | 2 157 fiches |
| PR non mergées du cœur (`app:collect:core-prs`) | après-midi | 5 821 |
| Tickets du cœur (`app:collect:core-prs --kind=issue`) | après-midi | 11 035 |
| PR mergées du cœur (`app:collect:core-prs --merged`) | après-midi → 15:45 | 26 168 (6 069 nouveautés ou demandes, toutes PR confondues) |
| Intervenants (`app:collect:contributors`) | soir | 641 dépôts, 4 272 personnes |

Agents (Sonnet 5.5) : classement des modules (6 lots), fiches éditeurs (6), liens PR/tickets ↔ fonctionnalités (22), extraction des fonctionnalités des modules (18), regroupement en classes (14).
Domaines des fonctionnalités (`agents/2026-11-27/domains/`) : 19 lots de 600 (classes et fonctionnalités hors classe), consigne `docs/agents/06-feature-domains.md` ; le lot 14 a été refait (le premier agent avait classé par mots-clés : résultat gardé à part, `rejected-014-keywords.json`) ; 10 855 domaines posés, 2 038 membres de classes rangés avec leur classe, 9 choix trop peu sûrs écartés. Relu sur ~130 exemples : juste dans 90 à 95 % des cas, à confirmer par un humain.

README et changelog (2026-11-29) : `app:collect:docs --workers=8` a lu 1 509 dépôts (magasin brut `RAW_DIR`, 26 Mo, 3 055 fichiers) ; 1 352 modules ont un README ou un changelog. Extraction des fonctionnalités des 1 106 modules jamais extraits (995 grâce à leur README) : 8 sous-agents Sonnet 5.5, lots de 145, consigne `docs/agents/04-extract-features.md` complétée (README, changelog), `agents/2026-11-29/readme-features/` ; 2 734 fonctionnalités importées, modules sans aucune fonctionnalité : 1 165 → 332. À regrouper en classes (pas encore fait).

## Restaurer

```bash
# base complète
createdb doli_modules_catalog_restore
pg_restore -d doli_modules_catalog_restore <DATA_DIR>/db/<fichier>.dump

# lire un instantané
zcat snapshots/<date>/modules.jsonl.gz | head -1 | jq .
```

## Rejouer toute la chaîne (ordre)

```bash
bin/console doctrine:migrations:migrate -n
bin/console app:features:import                                   # référentiel (config/catalog/referential.yaml)
bin/console app:collect:descriptors <dossiers de modules> <htdocs du cœur>
bin/console app:collect:woocommerce --site dolibiz
bin/console app:collect:github                                    # GITHUB_TOKEN optionnel
bin/console app:collect:dolistore                                 # ~1 h (Crawl-delay 2 s), reprend sur le cache
bin/console app:collect:core-prs                                  # PR non mergées
bin/console app:collect:core-prs --merged                         # PR mergées
bin/console app:collect:core-prs --kind=issue                     # tickets
bin/console app:catalog:dedupe
bin/console app:editors:build
bin/console app:collect:devcamps                                  # DevCamps (wiki) : éditeurs et contributeurs présents
bin/console app:editors:github-members                            # membres publics des organisations GitHub des éditeurs
bin/console app:collect:contributors --core-history               # historique git des dépôts et du cœur, adresses des commits par mois
bin/console app:contributors:email-accounts                       # compte GitHub de chaque adresse (recherche de commits GitHub)
bin/console app:collect:downloads                                 # téléchargements publics : fichiers des versions GitHub, SourceForge
bin/console app:editors:commits                                   # commits de chaque éditeur ; membres par compte et par adresse, périodes
bin/console app:analyse:modules                                   # hooks, triggers, surface d'impact, bonnes pratiques du code (après app:collect:docs)

# étapes à agents : export → consigne docs/agents/NN-*.md → import
bin/console app:classify:export <dir>        ; bin/console app:classify:import <dir>/result-*.json --source …
bin/console app:editors:export <dir>         ; bin/console app:editors:import <dir>/result-*.json
bin/console app:classify:core-export <dir>   ; bin/console app:classify:core-import <dir>/result-*.json --source … ; bin/console app:features:from-core
bin/console app:collect:docs --workers=8   # README et changelog (dépôts dont le commit a changé)
bin/console app:features:extract-export <dir>; bin/console app:features:extract-import <dir>/result-*.json --source …
bin/console app:features:block-export <dir>  ; bin/console app:features:group-import <dir>/result-*.json
bin/console app:core:calls-index ; bin/console app:features:hooks-export <dir> ; bin/console app:features:hooks-import <dir>/result-hooks-*.json

bin/console app:compute:similarity
bin/console app:snapshot:export <DATA_DIR>/snapshots
pg_dump -Fc -d <base> -f <DATA_DIR>/db/doli_modules_catalog_$(date -u +%F_%H%M).dump
```

Règle : **après chaque passage (collecte ou agents), un instantané + un dump**, et copier le dossier de travail des agents dans `agents/<date>/<étape>/` avant de le quitter.
