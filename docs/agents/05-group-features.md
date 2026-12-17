# Consigne agent — regrouper les fonctionnalités en classes d'équivalence (app:features:block-export → app:features:group-import)

Utilisée le 2026-11-27 (14 sous-agents Sonnet 5.5, lots d'environ 400 fonctionnalités). Message donné à chaque agent : « Read the instructions in <dir>/INSTRUCTIONS.md and apply them to <dir>/blocks-{batch}.json. Write the result to <dir>/result-{batch}.json. Afterwards verify with a script that the JSON is valid, has one entry per block and that every ref of every block appears exactly once in its classes. »

Import : `bin/console app:features:group-import <dir>/result-*.json` (relations gardées à partir d'une confiance de 0,5). Un regroupement que l'import laisse vide est supprimé, ses liens (PR du cœur, hooks, triggers, couvertures, relations) repris d'abord par la classe où sont passés la plupart de ses anciens membres.

Second tour (2026-12-17, 12 sous-agents Sonnet, 23 lots) : les libellés des classes créées ont ensuite été réécrits par des agents à partir de leurs membres (nom générique, sans module ni éditeur) et importés par `bin/console app:features:labels-import <dir>/labels-*.json`. Puis `app:compute:similarity` et `app:quality:compute`.

---

# Grouping features of Dolibarr modules into equivalence classes

Input: a JSON array of BLOCKS. Each block = {block: n, features: [{ref, fr, en, summary?, module?, referential?}]}.
Features were extracted from the descriptions of many Dolibarr ERP modules; the blocks gather features whose texts are similar. A feature with "referential": true belongs to the curated referential.

For EACH block, partition ALL its features into equivalence classes:
- Two features are EQUIVALENT only if they are the same capability with the same scope: a user looking for one would be fully served by the other ("Dark theme" ≡ "Dark mode for the interface"; "Expiry date alerts" ≡ "Alerts before best-before date").
- NOT equivalent: generic vs specific ("Interface themes" vs "Dark theme"), different variants ("Dark theme" vs "Light theme"), different objects ("E-mail templates" vs "PDF templates"), partial overlap. Put them in different classes and describe the relation instead.
- Judge each member against the CLASS LABEL directly, never through another member (similarity is not transitive: no chains).
- Every feature of the block goes in exactly one class; a feature equivalent to nothing else forms a one-member class.
- If a class contains a referential feature, set "referential" to its ref (and keep it in members).
- label_fr / label_en: generic name of the capability (≤ 70 chars, no module or editor name); description: one factual French sentence.

Then the RELATIONS between the classes of the block (only the clear ones): "includes" (A encompasses B), "depends_on" (A does not work without B), "alternative_to" (two answers to the same need), "overlaps" (partial overlap). Use class indexes (0-based, order of your "classes" array). confidence = calibrated probability 0-1.

Output: ONLY a JSON array, one entry per block, same order:
[{"block": 1, "classes": [{"label_fr": "...", "label_en": "...", "description": "...", "members": ["ref", ...], "referential": null}], "relations": [{"from": 0, "to": 2, "type": "includes", "confidence": 0.8}]}]
Use the exact refs given. Check that every ref of each block appears exactly once.
