# Contents

Documentation développeur.

## Traductions Svelte

Pour chaque scope Svelte du module (bo, app, front), placer les dictionnaires dans `<scope>/src/lib/translations/<lang>.ts` uniquement si des libellés sont nécessaires. Format obligatoire : `export default {"title":"Texte"} as const;` (objet JSON strict, pas de code TypeScript exécuté par Tooling). Clé publique : `<scope>.contents.<key>`. Tooling déploie les fichiers sous `<scope>/src/lib/translations/contents/<lang>.ts`, puis Languages persiste les clés après migrations. Le dossier initial est vide ; ne pas inventer de clés.

## Fondations / Foundations

FR : [ADR proposée](../adr/0001-editorial-publication.md). `PublicationState` isole les pointeurs de révision en mémoire ; la publication compare le brouillon attendu. Aucune persistance, API ou interface de publication n'est encore disponible. Les exceptions internes sont des diagnostics techniques ; les futures erreurs exposées seront traduites par le mécanisme natif.

EN: [Proposed ADR](../adr/0001-editorial-publication.md). `PublicationState` isolates in-memory revision pointers; publishing compares the expected draft. No persistence, API or publication UI is available yet. Internal exceptions are technical diagnostics; future exposed errors will use native translations.

## Persistance et publication / Persistence and publication

FR : trois tables manuelles DBAL, identité stable, locale et révisions immuables. La clé déclarée est optionnelle et qualifiée ; le slug ASCII est unique par locale, commun aux scopes pour ce premier contrat, sans édition de slug à ce stade. La génération compare-and-swap est incrémentée lors de chaque sauvegarde ou publication. Les numéros de révision correspondent aux générations de sauvegarde (des trous sont normaux). La sauvegarde du brouillon et son pointeur sont atomiques. L'historique et la lecture publiée sont internes ; aucune autorisation, exposition HTTP, résolution de langue active, assainissement HTML, média, attribution d'auteur ou FAQ structurée ne sont encore livrés. Les erreurs internes sont des clés stables, à traduire lors du raccordement des API. CI : SQLite réel et matrice PostgreSQL/MySQL/MariaDB, avec migrations up/down, isolation, conflits et rollback.

EN: three manual DBAL tables hold stable identity, locale and immutable revisions. The optional declared key is qualified; ASCII slug is unique per locale, shared across scopes in this initial contract, with no slug editing yet. The compare-and-swap generation increments on each save or publish. Revision numbers correspond to save generations (gaps are normal). Draft revision and pointer are atomic. History and published reads are internal; authorization, HTTP exposure, active language resolution, HTML sanitization, media, author attribution and structured FAQ are not delivered yet. Internal errors are stable keys for translation when APIs are connected. CI uses real SQLite and PostgreSQL/MySQL/MariaDB, with migration up/down, isolation, conflicts and rollback.
