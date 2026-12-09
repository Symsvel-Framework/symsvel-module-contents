# ADR 0001: Editorial content and publication / Contenu rédactionnel et publication

Status / Statut: proposed for review / proposé pour revue.

## FR

Contents porte les pages et rubriques rédactionnelles, la FAQ et les contenus légaux. Menus reste indépendant et référence les contenus par identité stable, pas par URL figée. Le Page Builder complexe est hors périmètre.

La première brique distingue la révision en rédaction de la révision publiée. La publication exige l'identifiant attendu du brouillon ; une modification éditoriale ne remplace jamais implicitement le pointeur public. Les révisions publiées devront être immuables. La persistance devra contrôler atomiquement les révisions, leur appartenance au même contenu et à la même langue, et la concurrence des écritures. Le modèle d'état pur de ce lot ne fournit pas cette transaction.

Les contenus et traductions rédactionnels seront des données runtime, distinctes des dictionnaires statiques Languages. Les interfaces natives, erreurs fonctionnelles et documentation sont FR/EN avec fallback EN pour l'interface. Le repli des contenus éditoriaux reste à arbitrer ; un document légal absent ne doit pas être remplacé silencieusement par un texte inadapté.

Les médias utiliseront Documents ; ACLs et Auth protègent l'administration, les aperçus et les contenus privés. Le HTML doit être assaini côté serveur avant exposition. GDPR reste propriétaire des consentements et de leurs actions. Les routes statiques SvelteKit, le SEO, la reprise des textes et les acceptations légales nécessitent un cadrage distinct.

## EN

Contents owns editorial pages, sections, FAQ and legal content. Menus remains independent and references content by stable identity, not a frozen URL. A complex Page Builder is out of scope.

The initial domain primitive separates a working revision from the published revision. Publication requires the expected draft identifier; editing never implicitly changes the public pointer. Published revisions must be immutable. Persistence must atomically validate revision ownership within the same content and locale and guard concurrent writes. The pure state model in this lot does not provide that transaction.

Editorial content and its translations will be runtime data, separate from static Languages dictionaries. Native interfaces, functional errors and documentation are bilingual FR/EN with English interface fallback. Editorial fallback remains to be decided; missing legal content must not silently resolve to an unsuitable text.

Media will use Documents; ACLs and Auth protect administration, previews and private content. HTML must be sanitized server-side before exposure. GDPR owns consent and its actions. Static SvelteKit routes, SEO, text migration and legal acceptances need separate design.

## Validation / Qualification

Unit tests cover the pure publication transition. No database schema, API, UI, native manifest integration or legal acceptance is delivered by this lot. Four-database tests, assembled CI and user-approved local crash tests remain required before release.
