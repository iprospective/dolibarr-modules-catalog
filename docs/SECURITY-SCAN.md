# Secrets publiés dans les dépôts de modules : détection et signalement

But : repérer les identifiants (clés d'API, mots de passe, clés privées, `conf.php` de Dolibarr…)
que des éditeurs ont publiés par erreur dans les dépôts GitHub publics de leurs modules, **pour les
prévenir** afin qu'ils les révoquent. C'est un service rendu aux éditeurs, pas une collecte.

## Règles

- **Aucun secret n'est essayé**, ni utilisé, ni vérifié auprès du service concerné.
- **Rien n'est conservé en clair** : un extrait masqué (`sk_l…Qx`), la longueur et une empreinte
  (SHA-256 tronquée, pour dédoublonner). La valeur n'existe qu'en mémoire pendant la lecture.
- Les résultats sont **hors git et hors de l'application publiée** :
  `data/doli-modules-catalog/security/<passage>/` (dossier `0700`, fichiers `0600`). Ils ne sont ni
  importés en base ni affichés sur le site.
- On ne publie jamais la liste. Chaque éditeur est prévenu **en privé**, de ses seuls dépôts.

## Lancer

```bash
D=<DATA_DIR>/security        # dossier de données hors du dépôt (voir docs/DATA.md)

# 1. une fois : référence des valeurs livrées par Dolibarr lui-même (clé de démonstration, exemples
#    de conf.php, placeholders Stripe…), présentes dans toutes les copies du cœur : on les écarte
bin/console app:security:scan-secrets $D --run=reference-dolibarr-core \
    --url=https://github.com/Dolibarr/dolibarr.git --timeout=14400 --make-baseline=$D/dolibarr-core-baseline.txt

# 2. tous les dépôts GitHub des modules du catalogue, historique complet (reprenable : relancer
#    avec le même --run continue là où le passage s'est arrêté)
bin/console app:security:scan-secrets $D --baseline=$D/dolibarr-core-baseline.txt

# un dépôt précis
bin/console app:security:scan-secrets $D --run=essai --only=owner/repo
```

Chaque dépôt est cloné (nu, complet) dans un dossier temporaire, lu par `git log -p` (lignes
ajoutées seulement), puis effacé. Un secret supprimé par un commit ultérieur **reste public** dans
l'historique : il est signalé (« non (historique) ») et doit être révoqué tout autant.

## Ce que produit un passage

| Fichier | Contenu |
|---|---|
| `report.md` | la liste par éditeur : dépôt, fichier:ligne (lien vers le commit), type, valeur masquée, confiance, encore en ligne ou non |
| `editors.csv` | une ligne par éditeur à prévenir (site, dépôts, nombre de secrets, dont sûrs, encore en ligne) |
| `findings.jsonl` | une ligne par secret (masqué), pour retraitement |
| `scanned.jsonl` | une ligne par dépôt lu (ou en erreur) : sert à reprendre un passage interrompu |

## Relire avant d'écrire

- **high** : format précis (clé AWS, Stripe live, jeton GitHub, clé privée, `$dolibarr_main_db_pass`
  dans un `conf.php`…). Presque toujours réel.
- **medium** : règle générique (`password = '…'`, identifiants dans une URL), fichiers d'exemple,
  mots de passe d'allure « par défaut » (`dolibarr…`). À vérifier en ouvrant le lien.
- Une clé privée trouvée dans une bibliothèque tierce embarquée (certificat de test d'un outil) n'est
  pas une fuite de l'éditeur : à écarter.

## Message type

> Bonjour, en recensant les modules Dolibarr publiés sur GitHub, nous avons remarqué que le dépôt
> `<owner/repo>` contient ce qui ressemble à <un mot de passe de base de données / une clé Stripe…>
> (`<fichier>`, ligne <n>, ajouté le <date>)<, encore présent dans la version actuelle | dans
> l'historique, même s'il a été retiré depuis>. Nous ne l'avons ni utilisé ni conservé. Nous vous
> conseillons de le **changer ou révoquer** (le retirer du dépôt ne suffit pas : l'historique reste
> public), puis éventuellement de nettoyer l'historique (`git filter-repo`) et d'activer la
> protection contre la publication de secrets de GitHub. — <signature>
