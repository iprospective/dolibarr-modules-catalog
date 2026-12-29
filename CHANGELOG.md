# Changelog

Toutes les évolutions notables. Format inspiré de [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/). Une entrée par livraison en production (date et version déployée) ; ce qui est seulement sur `dev` reste sous « Non publié ».

## [Non publié]

## 2026-12-29 — version f780f1441514

- Familles de dépôts : un dépôt vieux (version majeure de retard ou sans commit depuis le délai d'activité) est « obsolète » si tout ce qu'il contient est dans la référence, « abandonné » s'il garde des commits non fusionnés (nombre affiché : corrections ou fonctionnalités à examiner).

- Familles de dépôts : un dépôt est « périmé » s'il a une version majeure de retard sur le dépôt public le plus avancé de sa famille (une version plus récente vendue ailleurs n'est que signalée) ; quand l'original a disparu ou est périmé, le fork le plus avancé est suggéré, à valider en un clic (ou toutes les suggestions d'un coup) sur la page Familles de dépôts.

## 2026-12-23 — version 40f91192d6b3

- Familles de dépôts : sur la fiche d'un module, chaque dépôt est étiqueté original, actif, périmé et « référence suivie » ; l'index DoliMods installe depuis la référence — l'original s'il n'est pas périmé, ou le fork qu'un administrateur désigne (section Sources). Page d'administration « Familles de dépôts » : les modules dont l'original est périmé mais qui ont des forks actifs.

- Index DoliMods : la version d'un module est celle que déclare le code de son dépôt ; un dépôt dont le code a une version majeure de retard sur le module (original abandonné, module poursuivi dans un fork) n'est plus proposé.

- Index DoliMods : les étiquettes d'une version majeure inférieure à celle du code du module (vieilles étiquettes laissées en route) ne sont plus proposées comme versions : elles faisaient installer un module vieux de plusieurs années.

## 2026-12-21 — version 3a4d53bccbcd

- Index DoliMods : popularité de chaque module (étoiles et forks de ses dépôts d'origine, avis des membres) et sa note de qualité.

## 2026-12-21 — version 41a4a3e28078

- Page « Le module MMI DoliMods » (`/module-dolimods`) : ce que fait le module, son installation, l'ajout de ce catalogue comme dépôt ; encart bien visible sur l'accueil pour y mener.

## 2026-12-21 — version f86f63b736ee (index DoliMods pour le module MMI DoliMods)

### Ajouté
- Index DoliMods (`/repo/index.json`) : les modules dont le code est à la racine d'un dépôt git public, avec l'URL de ce dépôt d'origine (jamais une copie), sa branche par défaut comme canal « dev » et ses étiquettes de version comme versions — à ajouter comme dépôt dans le module Dolibarr MMI DoliMods. Chaque module y porte sa description et ses fonctionnalités (libellés de leur classe, en français et en anglais), pour la recherche par mots-clés ; ses domaines (ventes, stock…), sa catégorie, ses dépendances et conflits (ceux du cœur marqués), pour la recherche multicritère et l'installation en cascade. Ses liens mènent au site public (`DOLIMODS_PUBLIC_URL`, dolimods.org), quel que soit l'environnement qui le construit. Gardé en fichier, refait après chaque collecte ou lot ; servi seulement si l'administration le publie (réglage « Publier l'index DoliMods », fermé par défaut).
- Le miroir du code note les étiquettes de chaque dépôt avec ses branches (sans les télécharger).

## 2026-12-20 — version 094eb081af7e (dolimods.org, lien vers ai.iprospective.fr)

### Modifié
- Pied de page et « À propos » : le lien vers les outils d'intelligence artificielle mène à ai.iprospective.fr.
- Le catalogue s'appelle désormais dolimods.org : l'ancienne adresse y renvoie (redirection permanente, chemin conservé) ; les collectes se présentent sous ce nom.

## 2026-12-17 — version cfa9ae69df31 (regroupement des fonctionnalités en classes, compteurs des fonctionnalités, lots de données économes en mémoire)

### Modifié
- Fonctionnalités : nouveau tour de regroupement en classes, jugé par des agents bloc par bloc, sur les formulations extraites des modules qui ne l'avaient jamais été — 1 177 classes à plusieurs formulations (841 avant), 2 659 formulations rattachées (1 816), libellés des nouvelles classes réécrits à partir de leurs membres ; les modules similaires en profitent (3 085 modules en ont, 2 946 avant).

### Corrigé
- Lots de données : l'application en prod ne charge plus que les tables touchées par le lot (et celles vers lesquelles elles pointent), et de chaque ligne seulement ce que la comparaison exige ; l'export accepte une limite de mémoire plus haute. Un lot qui réécrit une grande table passe sur un petit serveur.
- Regroupement des fonctionnalités : une classe que l'import laisse vide ne perd plus ses liens (PR du cœur, hooks, triggers, relations) ; ils passent à la classe de ses anciens membres avant sa suppression.
- Rapport des secrets publiés : chaque secret dit combien de temps il a été lisible par tous — « exposé du … au … (durée) », de la première publication au commit qui l'a retiré, ou « exposé depuis le … » s'il est encore en ligne — pour aider l'éditeur à juger s'il doit le changer.
- Liste des fonctionnalités : le nombre de modules qui implémentent chacune et le nombre de PR / tickets du cœur liés sont stockés et recalculés avec les notes (après chaque collecte ou lot), au lieu d'être comptés ligne par ligne : tri et filtres « implémentée » / « liée au cœur » environ dix fois plus rapides.

## 2026-12-16 — version df08a6a9b71f (modules similaires par fonctionnalités, hooks reliés aux fonctionnalités, graphe du cœur par version, indexation des pages générales)

### Ajouté
- Hooks et triggers reliés aux classes de fonctionnalités qu'ils servent, avec pourquoi : décidé par le rôle de chacun (sa documentation, où le cœur l'appelle, dans quels contextes), jamais par des comptes — les modules qui les utilisent ne font que proposer des classes à examiner. Un hook générique n'est relié qu'aux fonctionnalités qui sont ce mécanisme ; un lien posé à la main n'est jamais remplacé.
- Indexation par les moteurs de recherche ouverte aux seules pages générales et à l'accueil (à quoi sert l'outil, à propos, mentions légales, confidentialité, contact, aide), listées dans `/sitemap.xml` et `/robots.txt` ; le reste du catalogue reste exclu le temps de l'affiner, et aucun lien n'est suivi (« nofollow » partout).
- Hooks, contextes et triggers : où le cœur les appelle, lu dans le code de sa dernière version publiée — pour un hook, les fichiers et fonctions qui l'exécutent avec les contextes que chaque fichier ouvre ; pour un contexte, la page qui l'ouvre et les hooks qu'elle appelle ; pour un trigger, la méthode qui le déclenche (Facture::validate() pour BILL_VALIDATE). Un hook ou un contexte que le cœur n'appelle pas est signalé comme propre à un module tiers, retiré ou calculé.
- Graphe du cœur version par version, de la 4 à develop : les modules et les dépendances que déclarait chaque version (lus dans ses descripteurs, au clone local de Dolibarr), ce qui est apparu depuis la version précédente en vert, et la liste des changements — modules ajoutés ou retirés, dépendances et conflits gagnés ou perdus.
- Copies privées des dépôts des modules tiers et de leurs forks (ceux qui apportent quelque chose) dans GitLab, rangées par propriétaire d'origine : importées par GitLab lui-même depuis la forge, sans intégration continue (le code tiers n'est jamais exécuté), tickets ni demandes de fusion ; suivies en base, la commande se relance sans refaire ce qui est fait.

### Modifié
- Modules similaires : calculés d'abord sur ce que font les modules (les fonctionnalités couvertes, pondérées par leur rareté, deux fonctionnalités proches comptant pour leur proximité), le texte du nom et de la description n'étant plus qu'un complément, ou le seul critère quand un module n'a pas encore de fonctionnalités. La fiche montre les fonctionnalités en commun (« A ≈ B ») et, au survol du score, sa part fonctionnelle et sa part textuelle. La recherche des doublons continue de lire la seule similarité du texte.
- Audit du code : le descripteur du module est contrôlé — numéro laissé à 500000 par le ModuleBuilder, init() et remove() redéfinies sans appeler _init() / _remove() (ce qui crée puis retire menus, droits, constantes et tables) ou sans en renvoyer le résultat. Les tests générés par le ModuleBuilder et laissés tels quels ne comptent plus comme des tests du module.
- Vulnérabilités connues des librairies : les réponses de la base OSV gardées en cache sont redemandées après 30 jours, pour suivre les nouveaux avis.

## 2026-12-13 — version 5c738370e997 (graphe du cœur, mentions légales dans la configuration)

### Ajouté
- Graphe des dépendances entre les modules du cœur (Cœur › graphe) : dessiné par Graphviz, groupé par famille, chaque module menant à sa fiche, sa taille selon le nombre de modules tiers qui en dépendent, les conflits en pointillé. Sur la fiche d'un module du cœur, son voisinage : ce dont il dépend, ce qu'il entraîne par ricochet, ce qui dépend de lui.

### Modifié
- Les coordonnées de l'éditeur du site (mentions légales, confidentialité) sont lues dans la configuration de chaque environnement (`LEGAL_*`), et non plus écrites dans les gabarits. Les exemples du code et des tests n'utilisent plus que des noms fictifs.

## 2026-12-12 — version d9cf0101a7e7 (pied de page et pages générales, devcamps récents, comptes au nom d'une société)

### Ajouté
- Comptes au nom d'une société (« jdupont-acme », « ACME jean », « Jean Dupont Acme ») : une commande les repère dans les logins et les noms, suggère le lien de membre de l'éditeur et retrouve la même personne sous un autre compte (même login, même nom, ou prénom seul parmi les membres de l'éditeur). Les cas sûrs s'enregistrent d'eux-mêmes (--apply, --apply-links) ; les comptes de service, les sigles et les prénoms portés par plusieurs personnes sont écartés.

### Corrigé
- Devcamps récents : les contributeurs présents apparaissent de nouveau. Le wiki ne les nomme plus depuis 2022 ; ils sont retrouvés par le début de l'adresse e-mail que la page d'inscription montre, rapproché des adresses de commits connues (parmi les membres de la société inscrite d'abord), quand une seule personne correspond. Seul le lien « présent à ce devcamp » est gardé, jamais l'adresse.

### Ajouté
- Pied de page sur tout le site : l'outil (à quoi il sert, la note, l'aide, les nouveautés, le contact), la communauté Dolibarr (association Dolibarr, Dolistore, Dolibarr Partner Community, partenaires, devcamps) et les crédits.
- Pages « À quoi sert l'outil », « À propos » (le projet, né dans la Dolibarr Partner Community, et l'idée d'un outil collaboratif), « Mentions légales », « Confidentialité » et « Contact » : un formulaire (captcha pour les visiteurs, champ piège, limite par adresse) dont les messages sont envoyés par e-mail et gardés pour l'administration (Admin › messages).

## 2026-12-11 — version de4e0bfbc075 (audit du code : PHP, paquet, librairies vulnérables, entretien)

### Ajouté
- Audit du code, suite : compatibilité PHP (ce que PHP a retiré ou rendu obsolète de la 7 à la 8.5, et la première version de PHP où le module ne fonctionne plus) ; paquet (langues, textes sans traduction, tables sans préfixe llx_) ; librairies embarquées confrontées à la base de vulnérabilités OSV ; fichiers du cœur copiés tels quels ; tests, intégration continue et activité lue dans l'historique. La note des bonnes pratiques en tient compte.

## 2026-12-11 — version 718dd641dbd8 (compatibilité calculée, audit du code, forks par famille, contexte en liste)

### Ajouté
- Compatibilité Dolibarr calculée depuis le code : l'interface du cœur est indexée version par version (fonctions, classes, traits, méthodes, fichiers) ; ce que chaque module en utilise donne la plage de versions où il peut tourner, ce qui la borne (« apparaît en 20 », « retiré du cœur en 23 ») et ce qu'il utilise d'introuvable. Les méthodes redéclarées avec une signature que PHP 8 refuse sont signalées à part. La note s'en sert : elle remplace les présomptions et abaisse une déclaration que le code dément.
- Audit du code des modules par un analyseur PHP : les règles Dolibarr sur tout le code (et non plus par motifs sur 200 fichiers), et le suivi des valeurs de la requête jusqu'aux requêtes SQL, à l'affichage, aux inclusions et à unserialize() ; pages publiques repérées. Notes de sécurité et de robustesse ; le détail des points relevés, avec lien vers la ligne dans le code, est réservé aux membres connectés.

### Ajouté
- Forks regroupés par famille dans le miroir du code : le dépôt d'origine et tous ses forks dans un seul dépôt git, chaque fork une source à part identifiée par son chemin ; l'historique commun n'est gardé qu'une fois. L'avance et le retard de chaque fork sur son origine sont calculés en local et affichés dans le tableau des sources de la fiche module.

### Modifié
- Fiche d'une fonctionnalité : son contexte devient une liste paginée (relation, fonctionnalité, nombre de modules, domaine), filtrable par type de relation et par libellé, triée par relation. Les fonctionnalités du même domaine ne sont plus énumérées : un lien mène à leur liste.

### Modifié
- Les collectes lisent les dépôts dans le miroir local du code au lieu de les cloner à chaque fois : documentation et code analysé, descripteurs des modules découverts, historique des contributeurs, images des README. Le miroir garde l'historique complet des commits (sans le contenu des anciennes versions) ; un dépôt trop lourd n'en garde que le dernier commit ; les branches sont notées à chaque mise à jour.

## 2026-12-07 — version 37b76d505d08 (code des modules, commits des copies locales, minimum Dolibarr des sources)

### Ajouté
- Code des modules : chaque dépôt d'un module (forks exceptés) est gardé chez nous à son dernier commit, en miroir git minimal mis à jour par `app:collect:code` (seul ce qui a changé est téléchargé ; seul le dossier du module quand le dépôt en contient plusieurs). Les membres connectés le consultent depuis la fiche (lien « Code ») : liste des fichiers, lecture de chacun, téléchargement du dossier en zip.

### Modifié
- Version minimale de Dolibarr de la fiche : quand aucune version publiée n'en déclare une fiable, elle est reprise des sources du module (le plus haut minimum exigé par ses dépôts et fiches, hors forks).

### Corrigé
- Commits des contributeurs : une copie locale qui contient plusieurs modules (ou tout Dolibarr) n'est plus lue en entier pour chacun d'eux, seulement dans le dossier du module. Les chiffres comptés à tort par une collecte précédente sont retirés à la suivante ; quand un module est lu dans plusieurs dépôts, chaque mois garde le plus grand nombre, au lieu de celui du dernier dépôt lu.

## 2026-12-02 — version 32787b2ce339 (compatibilité Dolibarr par source)

### Modifié
- Compatibilité Dolibarr lue source par source : le tableau des sources d'un module montre pour chacune ce qu'elle déclare (« 16 → 20 », ou « 18 et plus » quand seul le minimum est donné : un module qui exige Dolibarr N fonctionne avec) et sa dernière mise à jour (envoi sur le dépôt, sortie ou mise à jour en boutique). La fiche retient la plus récente de ses propres sources ; un minimum et un maximum contradictoires (« min 24, max 6 ») sont ignorés tous les deux. Quand un fork va plus loin que le module, la fiche le signale, sans le compter dans le score.

## 2026-12-02 — version 21d5099972a3 (éditeurs des contributeurs dans leur liste)

### Ajouté
- Liste des contributeurs : colonne « Éditeurs », les sociétés dont la personne est membre (elle ou l'un de ses comptes), les actuelles d'abord, les anciennes en grisé avec leur date de fin ; filtre par éditeur.

## 2026-12-01 — version e92b6d6c4837 (recherche plein texte des classes de fonctionnalités)

### Modifié
- Recherche des classes de fonctionnalités (liste des classes, suggestions de la recherche de modules, liste des fonctionnalités) : en plein texte, dans les libellés de la classe, ceux des formulations regroupées sous elle et leurs descriptions ; racines françaises (« factures » trouve « facturation »), sans accents, mots tapés pris comme débuts de mots, les plus pertinentes d'abord.

## 2026-12-01 — version 61a8c671500e (entretien et popularité des éditeurs jugés sur l'ensemble de leurs modules)

### Modifié
- Entretien d'un éditeur (fiche éditeur, « critère par critère ») : chacun de ses modules non abandonnés compte selon l'âge de sa dernière mise à jour — 100 % dans l'année, 90 % à 3 ans, 50 % à 6 ans, 0 à 10 ans et plus, linéaire entre les deux —, en moyenne. La répartition par année est affichée.
- Popularité d'un éditeur : ses étoiles, les forks de ses modules, ses téléchargements publics et chiffres d'usage (20 téléchargements valent une étoile), additionnés sur une échelle logarithmique ; tous les points à 200 (réglage `editor_pop_full`), la moitié vers 14.
- Note des éditeurs : l'entretien et la popularité y sont désormais jugés sur l'ensemble de ses modules (ci-dessus), avec le poids qu'ils ont dans le score des modules ; le reste de la qualité reste la moyenne de ses modules.

## 2026-12-01 — version e925421e773c (contribution des éditeurs en commits, adresses des commits, collaboration et bonnes pratiques dans le score, téléchargements publics, critères agrégés par éditeur, logos)

### Ajouté
- Adresses des commits : les adresses qui signent les commits (publiques dans git) sont gardées avec leur activité mois par mois, par module et pour le cœur de Dolibarr, et le compte GitHub auquel GitHub les rattache ; un auteur connu par son seul nom est rattaché à ce compte. Sur la fiche d'un contributeur, elles ne sont montrées que masquées. Elles serviront à rattacher chaque commit à la société pour laquelle il a été fait.
- Contribution des éditeurs en commits (fiche éditeur) : les commits faits pour chaque éditeur, sur ses modules, sur les modules des autres et dans le cœur de Dolibarr, sur 3 ans et en tout (`app:editors:commits`). Chaque commit est rattaché à une société : par l'adresse qui le signe (domaine de l'éditeur), par le compte qui le pousse (un compte à son nom), sinon par la période où son auteur en était membre — et à aucune quand plusieurs se chevauchent.
- Collaboration, nouveau critère du score des modules (5 points, pris à la popularité qui passe à 10) : le nombre de personnes qui ont commité dans le module, forks compris (une seule : 0 ; tous les points à 8). Colonne « Contrib. » dans la liste des modules.
- Bonnes pratiques Dolibarr, nouveau critère du score des modules (10 points, autant que la popularité ; les avis des membres passent de 25 à 15) : la note des contrôles automatiques de son code, neutre quand il n'est pas public. Les contrôles et leurs poids sont détaillés sur la page « Comment le score est calculé ».
- Téléchargements publics des modules (`app:collect:downloads`) : fichiers des versions publiées sur GitHub, fichiers des projets SourceForge ; comptés dans la popularité. Le Dolistore n'en publie pas (ni son API ni ses pages).
- Fiche éditeur, « Ses modules, critère par critère » : entretien et compatibilité en parts de ses modules (sans ceux remplacés, intégrés au cœur ou retirés), popularité en sommes (étoiles, téléchargements, forks), collaboration (personnes, médiane par module, part des modules faits à plusieurs), bonnes pratiques (note moyenne du code et règles les moins respectées sur l'ensemble de ses modules), avis de tous ses modules mis en commun.
- Équipe d'un éditeur dans sa note : ses membres (jusqu'à 5 points) et les personnes qui ont commité dans ses modules (jusqu'à 5 points ; modules connus seulement par un fork et modules de test exclus), sur une échelle logarithmique, seuils réglables. Colonne « Équipe » dans la liste des éditeurs.
- Membres d'un éditeur trouvés aussi par leur compte (« société-prénom ») et par leurs adresses de commit, chacun avec sa période d'appartenance ; un compte au nom de l'éditeur et d'une personne n'est plus compté parmi les comptes de l'éditeur.

### Corrigé
- Logos des éditeurs : cherchés aussi dans le logo que déclare la page (données structurées), dans les images chargées en différé, dans l'en-tête et dans l'image de partage quand elle est un logo ; à défaut de site et de compte, l'avatar du compte GitHub qui publie tous ses modules ; les recherches restées vaines peuvent être relancées (`app:collect:media --retry`). 185 logos de plus.
- Fonctionnalités d'un éditeur : toutes celles de ses modules, chacune ramenée à sa classe d'équivalence (seules celles du référentiel étaient montrées), avec une colonne des modules concernés.
- Un auteur de commits dont le nom git est une adresse e-mail ne garde que ce qui précède l'@.

## 2026-11-30 — version dc6bf3539e99 (surface d'impact des modules, DevCamps, notes de la communauté, cycle de vie selon la compatibilité)

### Ajouté
- Surface d'impact des modules (fiche module, « Ce que fait son code ») : ce qu'un module touche dans Dolibarr, élément par élément (tiers, produits, factures…) — onglets, extrafields, entrées de menu, droits du cœur vérifiés, tables du cœur modifiées ou remplies, modèles de documents et de numérotation, contextes de ses hooks, triggers — et ce qu'il ajoute en propre : objets, tables, menus, constantes, dictionnaires, droits, widgets, tâches planifiées, exports, imports, templates du cœur surchargés, feuilles de style et scripts chargés sur toutes les pages, API REST, pages publiques. Lu dans le descripteur, le code et les fichiers SQL des modules (désormais gardés dans le magasin brut), sans rien exécuter.
- Trois règles de qualité tirées de cette lecture : menus protégés par un droit, modèle du ModuleBuilder adapté, tables du cœur non modifiées.
- DevCamps de Dolibarr (Communauté › DevCamps, `app:collect:devcamps`) : lus sur le wiki et sur les pages d'inscription de dolibarr.org (sociétés des participants validés), avec leur date, les éditions annulées à part, et les éditeurs et contributeurs du catalogue reconnus parmi les inscrits (même nom, ou la société avec laquelle ils sont venus ; un éditeur est présent quand l'un de ses membres l'est). Seule la présence est gardée : jamais un nom isolé, ni rien d'autre de l'inscription.
- Notes des éditeurs et contributeurs : 2 points par DevCamp où ils étaient (6 au plus), 5 points pour un éditeur partenaire privilégié de l'association Dolibarr (réglables).

### Corrigé
- Cycle de vie : sans activité récente, la compatibilité décide. Compatible avec l'une des 3 dernières versions de Dolibarr : « stable » ; au-delà : « en sommeil » ; au-delà des 6 dernières : « abandonné ». Sans compatibilité connue, « abandonné » après 3 ans sans activité. Seuils réglables, règle détaillée sur la page « Comment le score est calculé ».

### Modifié
- Hooks et triggers : ce ne sont plus des fonctionnalités. Ils ont leurs propres tables, reliées aux modules (un module implémente un hook, ou réagit à un trigger, avec le lien vers le fichier). Pour chaque hook d'un module, les contextes où il est implémenté (fiche facture, liste des produits…) : ceux que teste la méthode, sinon ceux que déclare le descripteur ; les contextes ont leur table et leur page. Hooks et triggers sont aussi reliés aux classes de fonctionnalités qu'ils servent (liens à établir par leur rôle) ; la fiche d'une classe montre les hooks et triggers qu'utilisent ses modules. Pages « Hooks », « Contextes » et « Triggers » sous Fonctionnalités, filtre de la liste des modules par hook ou trigger.

### Ajouté
- Analyse du code des modules par un pipeline à étapes branchables (`app:analyse:modules`) : chaque étape lit le module et son code, chaque puits range ce qu'elles trouvent. Le magasin brut garde maintenant le code PHP des dossiers de modules (sans les bibliothèques embarquées), téléchargé en une fois.
- Bonnes pratiques Dolibarr vérifiées dans le code (fiche module, « Ce que fait son code ») : paramètres lus par GETPOST, valeurs échappées dans le SQL, jeton anti-CSRF des formulaires, droits vérifiés dans les pages, hooks et triggers qui renvoient une valeur, traductions chargées, pas de code de mise au point ni d'exécution de commandes. Chaque défaut avec sa ligne ; une note sur 100 pondérée.

### Corrigé
- Fonctionnalités en double : quand les fiches d'un même module (une par version de Dolibarr sur le Dolistore) sont fusionnées, les fonctionnalités que chacune décrivait avec les mêmes mots n'en font plus qu'une (avec tous leurs liens). `app:features:merge-duplicates` nettoie l'existant. Sur la fiche d'une classe, les formulations identiques de plusieurs modules tiennent sur une ligne, avec la liste de ces modules.

## 2026-11-30 — version 5961cca54fed (recherche par fonctionnalités, membres des éditeurs, hooks et triggers, Aide, limite de consultation)

### Ajouté
- Membres d'un éditeur : un membre est un contributeur qui fait partie de l'éditeur (salarié, associé…), à distinguer d'un prestataire qui y contribue ponctuellement. La fiche d'un éditeur sépare ses comptes GitHub (son organisation, les comptes à son nom) de ses membres. Le catalogue en trouve deux sortes : les comptes personnels qui publient surtout ses modules (au moins 3, et au moins 80 % de ce qu'ils publient), et les membres publics de ses organisations GitHub (`app:editors:github-members`). Un administrateur déclare ceux que GitHub ne montre pas (appartenance gardée privée) et retire ceux trouvés à tort. Ses décisions restent en production : aucun lot ne les touche. La liste des contributeurs indique qui est membre.

### Ajouté
- Recherche de modules par fonctionnalités : on en choisit plusieurs dans la liste des modules (suggestions au fil de la frappe, sans tenir compte des accents) et on garde les modules qui les implémentent toutes, ou au moins une. Chaque fonctionnalité vaut pour sa classe d'équivalence : les modules qui la décrivent avec d'autres mots sont trouvés aussi. Depuis la fiche d'une fonctionnalité, un lien lance cette recherche.

### Ajouté
- Fonctionnalités déduites du code des modules : les méthodes de hook de `class/actions_*.class.php` et les triggers traités dans `core/triggers/` (lus sans exécuter le code ; ne comptent pas le code commenté, les méthodes laissées vierges du module builder, les branches qui ne font qu'écrire dans le journal, ni les triggers du cœur trouvés dans une copie complète de Dolibarr) deviennent des fonctionnalités techniques (« Commande client : validation (trigger) », « Hook doActions : actions ajoutées sur les fiches »), rangées dans les domaines. Le lien module ↔ fonctionnalité garde son origine (déclarée, documentation, hook, trigger, humain) et pointe vers le fichier qui le prouve. La fiche d'un module liste ses hooks et triggers implémentés. `app:features:hooks`, après `app:collect:docs`.

### Ajouté
- Limite de consultation sans compte : au-delà de 30 pages du même type par minute (fiches de modules, d'éditeurs…) depuis une même adresse IP, erreur 403 avec le délai d'attente (`Retry-After`) ; les membres connectés ne sont jamais limités. Réglages dans Administration › Configuration › Comptes : limite active ou non, adresses IP jamais limitées (adresses ou plages CIDR). `robots.txt` demande aux robots de ne rien parcourir.

### Modifié
- Documentation (README, changelog, `docs/`) : plus de références internes (numéros de tickets, chemins de la machine de développement) ni de modules cités nommément ; le dossier des données est noté `<DATA_DIR>`.

### Modifié
- Dolibear : il lève sa baguette en tournoyant, le nom sort de l'étoile et flotte lentement en suivant ses gestes (un fil d'étincelles le relie à la baguette), puis il arme, fouette et l'envoie — en ligne droite, en tourbillon autour de lui avant de le lâcher, ou contre le bord de l'écran, où il glisse en crachant des étincelles. Il penche vers sa baguette et grandit un peu pendant le sort.

### Ajouté
- Menu **Aide** (grisé, en fin de menu) : comment l'outil est fait — vue d'ensemble (fonctionnalités, circuit des données, pile), base de données lue telle qu'elle est (tables, colonnes, liens, ce qui passe en production par lots et ce qui y vit), carte du code (dossiers, pages, commandes, modules JavaScript et styles), et les documents du dépôt : README, changelog, roadmap (nouvelle : `docs/ROADMAP.md`), données, comptes. Le Dashboard reste en gras dans le menu.

### Ajouté
- Images : un clic sur une capture d'écran d'un module ouvre un carrousel en fenêtre modale (image en grand, précédente / suivante, flèches du clavier, balayage au doigt, vignettes, Échap pour fermer). Sans JavaScript, le lien ouvre l'image comme avant.

### Modifié
- Fiche d'un module : retour à la mise en page d'avant (bloc Qualité en tête, puis cycle de vie et description), la mise en deux colonnes ne convenait pas.

## 2026-11-30 — version 74a64c3e7d06 (compatibilité, API du Dolistore, fiche module, « contributeur »)

### Corrigé
- Compatibilité : les présomptions (« minimum déclaré + 2 versions », « activité récente ») ne jouent plus que sans indice réel au-delà du minimum ; une branche « 20.0 » n'est plus dépassée par « minimum 19, + 2 » puis « activité récente » (certains modules affichaient 22). Un minimum ne compte que pour une version qui ne déclare pas de maximum, et la présomption ne dépasse plus la version actuelle de Dolibarr.

### Modifié
- Fiche d'un module : le bloc Qualité est à droite du cycle de vie et de la description (moitié de l'écran ; 4/12 - 8/12 sur écran moyen, avec les informations l'une sous l'autre ; empilés sur mobile, la qualité d'abord). Compatibilité : une version citée dans une phrase qui annonce un travail en cours (« en cours », « prévu », « planned », « WIP »…) ne compte plus comme prise en charge.

### Ajouté
- Collecte du Dolistore par son API (`app:collect:dolistore --api`, clé publique de Dolibarr dans `DOLISTORE_API_KEY`) : tous les produits en quelques minutes au lieu d'heures (version, compatibilité min/max déclarée sur la boutique, prix HT, éditeur, dates). Ce que l'API ne donne pas (catégories, version de PHP, description longue) est gardé des pages. L'API ne publie pas de nombre de téléchargements.
- Versions de Dolibarr prises en charge visibles sur la fiche d'un module et dans les listes : minimum déclaré → version la plus récente, déclarée ou déduite (branches du dépôt, README, changelog, activité récente), avec sa source. Colonne « Dolibarr » triable, filtre « prend en charge la version N ». Les tables des versions et des sources indiquent « Dolibarr déclaré ».

## 2026-11-29 — version aab8212ea82e (personnes et comptes, éléments de score)

### Ajouté
- Personnes et comptes : une personne regroupe ses comptes (compte GitHub, simple nom de commit) ; ses commits, ses contributions au cœur et sa note comptent tous ses comptes, la fiche d'un compte rattaché renvoie vers la personne, les listes et le tableau de bord comptent des personnes. Un nom de commit est rattaché quand GitHub relie lui-même ses commits à un compte (`app:people:link-github`, jamais sur une ressemblance de noms) ; un administrateur rattache ou détache librement depuis la fiche (décisions gardées dans `person_link`, prioritaires, jamais écrasées par un lot).
- Éléments de score enregistrés séparément (`score_item` : critère, points, explication, signal connu ou non) ; la note d'un module est leur somme aux poids de la configuration. Un changement de poids dans Administration › Configuration › Qualité refait aussitôt la somme (sans rien relire), puis les notes des éditeurs et intervenants ; boutons « Refaire la somme » et « Recalcul complet », commande `app:quality:resum`. Historique hebdomadaire des notes (`score_history`). Calculés dans chaque base à partir de ses propres données : jamais dans un lot.

### Modifié
- Critère de compatibilité : 4 points de moins (sur 20) par version de retard sur la dernière version stable, réglable (Administration › Configuration › Qualité) — un module pour la 22 a 12/20, pour la 20 4/20 (avant : 5 points par version, 0 dès 4 versions).

## 2026-11-29 — version f40c58d18ecc (lots de données, compatibilité, note des intervenants)

### Corrigé
- Compatibilité Dolibarr sous-estimée : seul le minimum déclaré (`need_dolibarr_version`) était lu, d'où « jusqu'à 13 » pour des modules maintenus pour la 20. La version la plus récente est maintenant déduite aussi des branches du dépôt nommées d'après une version (« 20.0 », « v21 » : lues par `ls-remote`), des versions citées dans le README et le changelog, et à défaut d'autre indice de l'activité récente (présumé : version actuelle − 2). La source est affichée dans l'explication du critère.

### Ajouté
- Note des intervenants : nouvel élément « contributions au cœur de Dolibarr » (PR fusionnées, taux d'acceptation, tickets, récence ; sur 100, poids réglables), qui compte pour un tiers à la moitié de la note selon le volume, sans jamais faire baisser celle d'un auteur de modules ; c'est toute la note d'un intervenant sans module. Il remplace le petit bonus des PR fusionnées. Détail affiché sur la fiche, réglages dans Administration › Configuration › Qualité.
- Migration de données par lots : `app:data:export` écrit le lot de ce qui a changé dans le catalogue depuis le précédent (lignes repérées par leur clé naturelle — clé de module, slug, référence… — relations comprises : portables entre dev et prod), `app:data:apply` l'applique en une transaction, dans l'ordre, sans rien réécrire d'identique (rejouer ne change rien), registre `data_batch`. Les comptes, la configuration, les avis, les décisions, les chiffres privés et les jetons de la prod ne sont jamais dans un lot. Lot complet (`--full`) : un instantané qui aligne une base. Les colonnes calculées à partir de ce qui ne vit qu'en prod (notes des modules, éditeurs et intervenants, moyenne des avis, cycle de vie, activité) ne sont jamais dans un lot : `app:quality:compute` les recalcule en prod après l'application ; un drapeau « test / réel » posé par un administrateur en prod est gardé.

### Modifié
- Les collectes et les calculs n'écrivent plus que ce qui change : notes et activités des éditeurs et intervenants mises à jour seulement si elles bougent, dates de dernière activité inchangées gardées telles quelles, dates « vu le » / « lu le » des modules, versions et sources avancées une fois par semaine au plus, README réappliqués seulement s'ils ont changé. Un calcul des notes sans nouveauté passe de ~8 500 lignes réécrites à 0.
- Cache des pages : chaque requête SQL qui écrit au moins une ligne (ORM ou SQL direct) note sa table (middleware DBAL) ; seules ces tables invalident les pages, au lieu de toutes à la fin de chaque commande.

## 2026-11-29 — colonnes des logos

### Modifié
- Logos et avatars dans une colonne dédiée des listes (Logo, Logo éd., Avatar ; masquables par le menu Colonnes), et après le nom dans le titre des fiches.

## 2026-11-29 — logos, avatars et captures d'écran

### Ajouté
- Logos des éditeurs (logo de leur site, sinon leur compte GitHub, sinon l'icône du site ; logos blancs sur fond transparent écartés), avatars GitHub des intervenants, captures d'écran des modules (images de leur README et galerie de leur fiche Dolistore) : `app:collect:media`, images gardées chez nous (réencodées en WebP, SVG sans script ni référence externe), servies par `/media/…` avec un cache d'un an. Carrousel des logos des principaux éditeurs et trois lignes d'avatars des principaux contributeurs sur le dashboard ; logos et avatars dans les listes et sur les fiches (initiales à défaut) ; captures sur la fiche module.

## 2026-11-29 — HTML minifié

### Modifié
- HTML minifié à l'envoi (blancs et commentaires ; `pre`, `textarea`, `script` et `style` intacts ; réglage « HTML minifié » dans Affichage) ; les noms du Dolibear ne sont plus dans la page mais chargés à part (`/dolibear.json`) : dashboard de 32,8 à 22 Ko.

## 2026-11-29 — assets en modules

### Modifié
- Assets en modules : styles en SCSS (un module par sujet) compilés compressés, JavaScript découpé en modules ES (menu, colonnes, listes, modales ; Dolibear chargé sur le dashboard seulement), minifiés et versionnés par AssetMapper ; plus aucun style ni script dans les gabarits.

## 2026-11-29 — troisième mise en production du jour

### Corrigé
- Déploiement bloqué au `cache:warmup` : les réglages ne sont plus chargés que pour les commandes du catalogue (`app:*`).

### Ajouté
- Paramètres d'administration en onglets et sections (Comptes, Qualité, Cycle de vie, Affichage, Collectes) : poids des critères du score (ramenés à 100), règles de la note des éditeurs et intervenants (décroissance par rang, poids des modules obsolètes, points pour le nombre de modules, part des avis, prudence), seuils du cycle de vie et de l'activité, lignes par page, sources avant défilement, Dolibear, cache des pages, valeurs par défaut des collectes ; les valeurs par défaut reprennent le comportement précédent.

### Modifié
- Lignes des listes alternées sur fond gris léger.

## 2026-11-29 — seconde mise en production du jour

### Ajouté
- README et changelog des modules : magasin brut des fichiers lus dans les dépôts (`RAW_DIR`, avec le commit de chaque dépôt) ; `app:collect:docs` ne relit que les dépôts dont le commit a changé (workers en parallèle, `--offline` pour retraiter le magasin sans réseau) ; section « Documentation du dépôt » sur la fiche module (Markdown sans HTML ni images, liens relatifs vers le dépôt) ; README et changelog ajoutés au texte d'extraction des fonctionnalités. Données : 1 352 modules documentés, 2 734 fonctionnalités extraites des README (modules sans fonctionnalité : 1 165 → 332).
- Cache des pages du menu principal : table `cache_stamp` (version et date de dernière écriture de chaque table, mises à jour à chaque écriture de l'ORM et à la fin des commandes `app:*`) ; une page n'est recalculée que si une table qu'elle affiche a changé (≈ 10 ms servie du cache) ; `app:cache:touch` après un rechargement de données ; dashboard indexé sur ces versions.

### Modifié
- Mise en page aérée : marges de 5,5 % en grand écran, cellules et titres plus espacés, survol des lignes de tableau, prix sur une ligne.

## 2026-11-29 — version f769f195445d

### Ajouté
- Pleine largeur sur toutes les pages ; dashboard en 3 colonnes ; chiffres groupés et colorés (catalogue, fonctionnalités avec leurs catégories, PR et tickets du cœur) ; liens « Tous les… » en boutons légers ; notes des éditeurs dans le panneau des éditeurs ; nombre d'intervenants publiant des modules ; sources longues dans une zone défilante (originaux d'abord, forks ensuite).

### Modifié
- Vitesse des pages : comptages groupés dans les listes de modules (104 → 6 requêtes), relations des classes préchargées (74 → 3), filtre « implémentée » par `EXISTS` (1 s → 0,14 s), index trigrammes et GIN sur les PR et tickets du cœur (extension `pg_trgm`), dashboard en cache.

## 2026-11-28 — versions du jour, jusqu'à f986698722e3

### Ajouté
- Menu principal responsive (bouton ☰ sous 900 px) ; grand logo Dolibarr à côté du titre du dashboard ; le Dolibear animé du dashboard (se promène, s'accroche aux menus, tapote les blocs et en fait sortir le nom d'un module, d'un éditeur, d'un intervenant…, fuit la souris ; immobile si le navigateur demande moins d'animations) ; liens « Tous les… » sous les panneaux.
- Site public, jamais indexé (consultation sans compte ; compte, avis et administration réservés aux connectés ; `X-Robots-Tag` et meta `noindex, nofollow`) ; fil d'Ariane ; modèle type de liste (`templates/_list.html.twig`, `App\ListView`) : tri, filtres, pagination, colonnes optionnelles, plusieurs listes par page rechargées en AJAX, appliqué à toutes les listes ; logo Dolibarr et favicon.
- Inscription en libre-service (confirmation par e-mail, activation par un administrateur, groupes Inscrits / Membres / Administrateurs) ; captcha « Dolibear » ; compte commun ; mot de passe changé par lien à usage unique.
- Modules publiés hors GitHub (GitLab.com, Framagit, Codeberg, Gitea, Gogs, SourceForge, Packagist, GitLab d'éditeurs) ; forges rattachées à un éditeur, groupes GitLab ; page des forges ; un module trouvé à plusieurs endroits fusionne ses sources (la version la plus récente fait foi).
- Qualité des modules : avis et notes des membres (modules et éditeurs), score sur 100 expliqué (entretien, compatibilité, popularité, avis, éditeur, transparence ; valeur neutre si inconnu) ; bouton admin « module de test ».
- Cycle de vie des modules (actif, stable, en sommeil, abandonné, remplacé, intégré au cœur, retiré) ; activité des éditeurs et intervenants ; note des éditeurs et intervenants fondée sur leurs meilleurs modules, les plus récents et les plus notés, nombre de modules compris ; note de l'éditeur dans la liste des modules.
- Partenaires privilégiés Dolibarr ; numéros de modules réservés (wiki) ; page des sources de l'outil.

## 2026-11-27

### Ajouté
- Couverture GitHub complète : recherche découpée par dates, dépôts des comptes éditeurs, forks à commits propres rattachés à leur parent ; descripteurs en Windows-1252 ; une erreur sur un dépôt n'arrête plus la collecte.
- Doublons de modules (fiches par version, titres commerciaux, boutiques) : fusion des seuls cas sûrs, page d'administration pour trancher les autres.
- Domaines des fonctionnalités (taxonomie à deux niveaux), page Domaines, « Qui a travaillé sur… ? » par domaine.
- Détection des secrets publiés dans les dépôts GitHub des modules (`app:security:scan-secrets`, valeurs jamais conservées en clair) et procédure de signalement aux éditeurs (`docs/SECURITY-SCAN.md`).
- Tri et filtres par colonne ; filtre « implémentée oui / non » ; fonctionnalités « demandées » créées depuis les PR et tickets du cœur ; page « Qui a travaillé sur… ? » (export CSV) ; intervenants (committers des dépôts de modules, auteurs du cœur) ; page d'accueil avec indicateurs ; PR mergées du cœur ; instantanés des données (`app:snapshot:export`) ; `docs/DATA.md` et `docs/agents/`.
- Regroupement des fonctionnalités : similarité textuelle (affichée, ne décide rien) et classes d'équivalence jugées bloc par bloc ; relations entre classes ; page des classes.
- Tickets du cœur et corps des PR (citations, 👍) ; liens fonctionnalité ↔ PR / ticket ; extraction des fonctionnalités décrites par chaque module.
- Collecteurs Dolistore, GitHub, PR du cœur, boutiques WooCommerce ; dédoublonnage ; similarité entre modules ; référentiel de fonctionnalités et classement des modules ; fiches éditeurs ; pagination.
- Socle : modèle de données, inventaire des modules par analyse statique des descripteurs, import des `docs/features.yml`, pages modules / dépendances / fonctionnalités, connexion, licence GPL-3.0-or-later.

### Corrigé
- Liste des modules en erreur 500 quand une clé de module contenait un tiret (`dolistore-<id>`).
- Collecte GitHub interrompue par un numéro de module hors bornes.
- Fiche d'une classe en erreur 500 avec la relation « recoupe ».
- Doublon de contribution quand un module est connu par deux dépôts.
