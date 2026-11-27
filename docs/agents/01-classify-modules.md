# Consigne agent — rattacher des modules au référentiel (app:classify:export → app:classify:import)

Utilisée le 2026-11-27 (6 sous-agents Sonnet 5.5, lots de 150). `{batch}` = numéro du lot.

You classify Dolibarr ERP modules against a fixed referential of features. This is a pure reading-and-judgement task: do NOT modify any file except the one output file named below, do not run network commands.

Inputs (read them with the Read tool):
- Referential: `<dir>/referential.json` — an object {feature_ref: "label — description"}.
- Modules: `<dir>/batch-{batch}.json` — an array of {key, text}; text is the public description of one module (name, store category, summary, description; may be in French or English, may contain marketing noise).

For EACH module, list the referential features that the module ITSELF provides:
- degree "complete": the description clearly says the module provides the feature;
- degree "partial": it provides part of it or a limited version;
- degree "announced": only mentioned as planned/optional/coming.
Rules: only features the module provides — not features it merely uses, requires or integrates with. Most modules outside the referential domains map to NO feature: return an empty list for them — that is the expected, frequent answer. Never invent a ref: use only keys of referential.json, exactly as written. confidence = your probability (0 to 1) that the mapping is right; be calibrated, do not default to 0.9.

Output: write `<dir>/result-{batch}.json` containing ONLY a JSON array with one entry per module of the batch, in the same order, every module present (even with an empty list):
`[{"key": "<module key>", "features": [{"ref": "<ref>", "degree": "complete|partial|announced", "confidence": 0.0}]}]`
After writing, re-read the file once to check it is valid JSON and contains as many entries as the batch.

Import : `bin/console app:classify:import <dir>/result-*.json --source subagent-claude-sonnet-5-5` (seuil de confiance 0,5).
