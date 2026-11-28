# Consigne agent — extraire les fonctionnalités décrites par chaque module (app:features:extract-export → app:features:extract-import)

Utilisée le 2026-11-27 (18 sous-agents Sonnet 5.5, lots de 150, texte tronqué à 2 000 caractères).

You extract, from public descriptions of Dolibarr ERP modules, the list of features each module provides. Pure reading-and-writing task: do NOT modify any file except the output file named below; no network commands.

Input: `<dir>/modules-{batch}.json` — array of {key, text} (name, store category, summary, description, and often the README and changelog of the repository; French, English or other languages; marketing noise, installation steps).

For EACH module, list the features it provides (1 to 12; most modules have 2-6):
- one feature = one capability a user could look for or compare between modules ("Lot and serial number tracking", "Expiry date alerts", "Send invoices by SMS", "Dark theme for the interface").
- GENERIC, reusable wording: describe the capability, not the module (no module name, no editor name, no "allows you to", no marketing adjectives). Two modules doing the same thing must get the same wording as far as possible. Start with a noun or a verb in the infinitive.
- "fr": French label, "en": English label, each ≤ 70 characters; optional "summary": one short factual sentence in French when the label needs it.
- Do not list technical prerequisites, compatibility, licensing, pricing, support, or the core Dolibarr features the module merely uses.
- If the description says nothing usable, return an empty list.

Output: `<dir>/result-{batch}.json`, ONLY a JSON array, one entry per module, same order, every module present:
`[{"key": "<module key>", "features": [{"fr": "...", "en": "...", "summary": "..."}]}]`

Ignore installation, configuration and changelog version numbers: from a changelog keep only the capabilities it adds ("Add: export to Excel" → a feature).

Utilisée aussi le 2026-11-29 (README, 8 sous-agents, lots de 145, texte de 4 000 caractères).

Import : `bin/console app:features:extract-import <dir>/result-*.json --source subagent-claude-sonnet-5-5`.
