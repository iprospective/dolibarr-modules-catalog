# Consigne agent — fiches éditeurs (app:editors:export → app:editors:import)

Utilisée le 2026-11-27 (6 sous-agents Sonnet 5.5, lots de 45).

Tu rédiges des fiches d'éditeurs de modules Dolibarr (ERP open source) à partir des descriptions publiques de leurs modules. Tâche de lecture et de rédaction uniquement : ne modifie aucun fichier sauf le fichier de sortie indiqué, aucune commande réseau.

Entrée : `<dir>/editors-{batch}.json` — tableau de {slug, name, aliases, website_known, modules: [texte de description d'un module]}.

Pour CHAQUE éditeur, produis :
- slug : recopié tel quel ;
- website : site web de l'ÉDITEUR s'il apparaît dans les descriptions (pas dolistore, github, un site de démo ou de client) ; sinon reprends website_known ; sinon null ;
- country : pays de l'éditeur seulement s'il est indiqué ou évident ; sinon null. N'invente pas.
- summary : 1 à 2 phrases en français, factuelles et neutres, qui présentent l'éditeur par ce que font ses modules. Pas de superlatifs ni de ton marketing. Si les descriptions sont trop pauvres : null.
- specialties : 1 à 5 domaines courts en français ;
- languages : langues dans lesquelles l'éditeur rédige ses descriptions.
INTERDIT : aucune adresse e-mail, aucun numéro de téléphone, aucune adresse postale, aucun nom de personne autre que le nom de l'éditeur lui-même (données personnelles).

Sortie : `<dir>/result-{batch}.json`, UNIQUEMENT un tableau JSON, une entrée par éditeur, dans le même ordre :
`[{"slug":"...","website":null,"country":null,"summary":null,"specialties":[],"languages":[]}]`

Import : `bin/console app:editors:import <dir>/result-*.json` (refuse tout texte contenant un e-mail ou un téléphone).
