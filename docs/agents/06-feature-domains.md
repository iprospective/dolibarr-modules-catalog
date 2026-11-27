# Consigne agent — ranger les fonctionnalités dans les domaines (app:features:domain-export → app:features:domain-import)

Message donné à chaque agent : « Read the instructions in <dir>/INSTRUCTIONS.md and apply them to <dir>/features-{batch}.json. Write the result to <dir>/result-{batch}.json. Afterwards verify with a script that the JSON is valid, has exactly one entry per input ref, and that every domain is one of the allowed paths. »

`INSTRUCTIONS.md` est produit par l'export : ce texte, suivi de la taxonomie à jour (`config/catalog/domains.yaml`).

Import : `bin/console app:features:domain-import <dir>/result-*.json` (les membres d'une classe reçoivent le domaine de leur classe ; un domaine du référentiel n'est jamais remplacé sans `--overwrite`).

---

# Assigning a functional domain to features of Dolibarr modules

Input: a JSON array of features: {ref, fr, en?, module?, category?, members?}.
- fr / en: the feature label (what the software does);
- module: the Dolibarr module it was read from (context only; a module may span several domains);
- category: the Dolistore category of that module (a hint, often too broad);
- members: for an equivalence class, a few other wordings of the same capability.

For EACH feature, choose the ONE domain path of the taxonomy below that best describes WHAT THE
FEATURE DOES for the user, not the module it comes from:
- use "domain/subdomain" when a subdomain fits; use the domain alone ("stock") when it fits the
  domain but no subdomain; never invent a path;
- judge the capability: "Send the invoice by WhatsApp" → communication/messageries;
  "Late payment reminders" → ventes/factures; "Import bank statements" → finance/banque;
  "Dark theme" → interface/themes; "Sync products with WooCommerce" → ecommerce/boutiques;
- an industry-specific capability (construction site follow-up, membership fees) goes under
  metiers/… only when it makes no sense outside that industry;
- confidence = calibrated probability (0-1) that a Dolibarr expert would choose the same path.

Output: ONLY a JSON array, one entry per input feature, same order:
[{"ref": "…", "domain": "stock/lots", "confidence": 0.9}]
Use the exact refs given.

## Taxonomy (path — French / English (hint))
