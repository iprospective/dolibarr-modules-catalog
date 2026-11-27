# AGENTS.md — Doli Modules Catalog

Application Symfony 8 (Doctrine ORM + PostgreSQL, Twig, SecurityBundle form login, Messenger).

- Conception et découpage : voir le README et la doc de conception du projet (catalogue collaboratif des modules Dolibarr).
- Code et identifiants en anglais ; textes d'interface en français.
- **Ne jamais exécuter (`include`/`require`) un descripteur de module collecté** : code tiers non fiable. Les descripteurs se lisent par analyse statique (`nikic/php-parser`), cf. `src/Dolibarr/DescriptorParser.php`.
- Les données collectées ne s'éditent pas à la main (le rejeu d'un collecteur les écrase) ; seules les assertions humaines (couvertures validées…) sont éditables.
- Fixtures et exemples : données fictives uniquement.
- Tests : `bin/phpunit` (base `<db>_test`), à livrer avec le code.
