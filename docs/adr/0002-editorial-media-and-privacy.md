# ADR 0002: Editorial documents and GDPR / Documents rédactionnels et GDPR

Status / Statut: proposed for review / proposé pour revue.

## FR
Documents gère les octets, l'intégrité, le stockage et les réponses HTTP. Contents doit posséder les relations aux révisions et les contrôles d'accès. Une URL de stockage public est immédiatement accessible, indépendamment de la publication d'une page : elle ne doit pas servir pour une pièce jointe de brouillon. Proposition : stockage privé, FK restrictive vers Documents, références versionnées, lecture BO via ACL et lecture publique uniquement via une relation à une révision publiée, scope autorisé et locale publique. Les téléchargements et aperçus passent par les contrats Documents ; les réponses publiques nécessitent la validation du contrat HTTP/CORS. Ne jamais supprimer des fichiers encore référencés dans l'historique. La création physique est hors transaction métier englobante, comme prévu par Documents ; une gestion durable des fichiers orphelins et des interruptions doit être qualifiée avant les endpoints d'upload.

GDPR reste propriétaire des consentements, du contact pour l'exercice des droits et de /privacy. Proposition : GDPR déclare une identité rédactionnelle stable via ContentDefinitionProvider et consomme la révision publiée sans repli de langue légal. Les textes existants dans les traductions ne sont ni écrasés ni migrés automatiquement. Tant que l'intégration n'est pas qualifiée, le rendu GDPR existant reste inchangé. Aucun texte réglementaire fictif, aucune acceptation automatique.

## EN
Documents owns bytes, integrity, storage and HTTP responses. Contents must own revision relationships and authorization. A public storage URL is immediately accessible regardless of page publication; it must not be used for draft attachments. Proposal: private storage, restrictive FK to Documents, revision-scoped references, BO reads via ACL and public reads only through a published revision relationship with allowed scope and public locale. Downloads and previews use Documents contracts; public responses require HTTP/CORS qualification. Never delete files still referenced in history. Physical creation stays outside enclosing business transactions as required by Documents; durable orphan and interruption handling must be qualified before upload endpoints.

GDPR retains consent, rights contact and /privacy ownership. Proposal: GDPR declares a stable editorial identity through ContentDefinitionProvider and consumes a published revision without legal language fallback. Existing translated texts are neither overwritten nor automatically migrated. Until integration is qualified, existing GDPR rendering remains unchanged. No fictitious regulatory text or automatic acceptance.

No media or GDPR code is implemented by this ADR / Aucun code média ou GDPR n'est livré par cette ADR.
