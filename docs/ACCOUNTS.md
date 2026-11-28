# Comptes, inscription et configuration (RM3926)

## Groupes

| Groupe | Rôle | Droits |
|---|---|---|
| Inscrits (lecture) | `ROLE_USER` | groupe limité où arrivent les nouveaux comptes : consultation du catalogue |
| Membres | `ROLE_MEMBER` | pourront proposer des changements (V2, RM3866) |
| Administrateurs | `ROLE_ADMIN` | Administration › Comptes, Configuration, Doublons ; plusieurs possibles |

Un administrateur ne peut ni se désactiver ni se retirer lui-même du groupe des administrateurs.
Un changement de groupe, de statut ou de mot de passe déconnecte les sessions ouvertes du compte.

## Compte commun et mot de passe

- **Compte commun** (accès partagé, ex. `dolibarr@iprospective.fr` du DevCamp) : celui qui est
  connecté ne change ni les réglages (nom, panneaux, Gravatar : valeurs par défaut) ni le mot de
  passe. `bin/console app:user:create <email> --shared` (ou `--not-shared`), ou Administration ›
  Comptes. Jamais administrateur.
- **Changer son mot de passe** : toujours par un lien envoyé par e-mail (Mon compte › « M'envoyer
  le lien », ou « Mot de passe oublié ? » sur la page de connexion), valable une heure et une seule
  fois (il porte une empreinte du mot de passe actuel) ; même réponse quelle que soit l'adresse ;
  3 demandes par heure ; un e-mail confirme le changement, les sessions ouvertes sont fermées.
- **Administrateurs** : jamais par e-mail, seulement en ligne de commande sur le serveur :
  `bin/console app:user:create <email> --ask-password`.

## Inscription en libre-service

Fermée par défaut : Administration › Configuration › « Inscription ouverte ».

1. `/inscription` : e-mail, nom, mot de passe (12 caractères au moins) ; même réponse que l'adresse
   soit connue ou non (pas d'énumération des comptes) ; champ piège pour les robots ; 5 inscriptions
   par heure et par adresse IP.
2. Lien signé envoyé par e-mail (valable `verification_hours`, lié au compte et à son adresse).
3. Compte en attente : chaque administrateur est prévenu par e-mail (`notify_admins`) ; il l'active
   dans Administration › Comptes › « À activer », en choisissant son groupe ; le compte reçoit un e-mail.

Réglages (table `setting`, valeurs par défaut dans `App\Account\AppSettings::DEFINITIONS`) :
inscription ouverte, vérification de l'e-mail, validité du lien, activation par un administrateur,
groupe des nouveaux comptes (jamais « Administrateurs »), prévenir les administrateurs, domaines
d'e-mail acceptés.

## E-mails

`MAILER_DSN` (défaut `null://null` : aucun envoi) et `MAILER_FROM` (`.env`). En production, les
poser dans l'environnement de l'application avant d'ouvrir l'inscription, par exemple
`MAILER_DSN=sendmail://default` ou `smtp://localhost:25` si le conteneur a un relais.

## Mon compte

Lien en haut à droite (nom + ⚙) : nom affiché, panneaux du tableau de bord, Gravatar (empreinte
SHA-256 de l'e-mail ; décoché : silhouette locale, aucun appel à gravatar.com).
