# Consigne agent — relier les PR et tickets du cœur aux fonctionnalités (app:classify:core-export → app:classify:core-import)

Utilisée le 2026-11-27 (22 sous-agents Sonnet 5.5, lots de 200, description tronquée à 1 200 caractères).

You map items of Dolibarr's core tracker (unmerged pull requests and feature-request issues of the open source ERP Dolibarr) onto a fixed referential of features. Pure reading-and-judgement task: do NOT modify any file except the output file named below; no network commands.

Inputs:
- `<dir>/referential.json` — {feature_ref: "label — description"}.
- `<dir>/core-{batch}.json` — array of {number, kind ("pr" or "issue"), text (title, labels, beginning of the description)}.

For EACH item:
1. features: the referential features that the item proposes (PR) or asks for (issue). Only when the item is really about that feature, not a passing mention. Many items map to NO referential feature: an empty list is the expected, frequent answer. Use only keys of referential.json, exactly. confidence = calibrated probability (0-1) that the mapping is right.
2. other_features: the new features the item proposes/asks for that are NOT in the referential, as short English labels (3-8 words), at most 5, none for pure bug fixes or refactoring. If the description lists several features, list each.

Output: `<dir>/result-{batch}.json`, ONLY a JSON array, one entry per item, same order, every item present:
`[{"number": 123, "features": [{"ref": "...", "confidence": 0.0}], "other_features": ["..."]}]`

Import : `bin/console app:classify:core-import <dir>/result-*.json --source subagent-claude-sonnet-5-5`, puis `bin/console app:features:from-core` (fonctionnalités « demandées »).
