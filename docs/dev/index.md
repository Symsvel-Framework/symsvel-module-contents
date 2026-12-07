# Contents

Documentation développeur.

## Traductions Svelte

Pour chaque scope Svelte du module (bo, app, front), placer les dictionnaires dans `<scope>/src/lib/translations/<lang>.ts` uniquement si des libellés sont nécessaires. Format obligatoire : `export default {"title":"Texte"} as const;` (objet JSON strict, pas de code TypeScript exécuté par Tooling). Clé publique : `<scope>.contents.<key>`. Tooling déploie les fichiers sous `<scope>/src/lib/translations/contents/<lang>.ts`, puis Languages persiste les clés après migrations. Le dossier initial est vide ; ne pas inventer de clés.

## Fondations / Foundations

FR : [ADR proposée](../adr/0001-editorial-publication.md). `PublicationState` isole les pointeurs de révision en mémoire ; la publication compare le brouillon attendu. Aucune persistance, API ou interface de publication n'est encore disponible. Les exceptions internes sont des diagnostics techniques ; les futures erreurs exposées seront traduites par le mécanisme natif.

EN: [Proposed ADR](../adr/0001-editorial-publication.md). `PublicationState` isolates in-memory revision pointers; publishing compares the expected draft. No persistence, API or publication UI is available yet. Internal exceptions are technical diagnostics; future exposed errors will use native translations.
