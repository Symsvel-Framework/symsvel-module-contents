# ADR 0004: Optional editorial versioning and acceptance / Versionnement éditorial facultatif et acceptation

Status / Statut: design proposal, implementation pending / proposition de conception, implémentation à venir.

## FR

### Décision de principe
Un booléen `revision` au niveau de l'identité Contents, désactivé par défaut et commun à toutes ses traductions, distingue le contenu ordinaire du contenu à versionnement officiel. Il n'y a pas de second moteur de publication. Les pointeurs brouillon/publié, le CAS, les révisions techniques, les identités et URLs stables, les médias et les contrôles d'exposition restent ceux des ADR 0001 à 0003.

En mode ordinaire, l'interface propose Enregistrer le brouillon et Publier, sans numéro de révision ni historique utilisateur. Publier depuis un formulaire modifié doit enregistrer et promouvoir atomiquement le contenu, sous les droits edit et publish du même principal. Une erreur laisse la publication précédente intacte. Aucune purge des anciennes révisions ou réservations Documents n'est introduite par cette décision ; une politique de conservation et une procédure de purge séparées doivent être qualifiées.

En mode versionné, l'historique est disponible. La version officielle est distincte du numéro technique de révision et progresse à chaque nouvelle révision publiée, pas à chaque sauvegarde. Proposition : compteur par identité et langue, compatible avec les publications indépendantes par langue ; chaque version référence exactement une révision et sa date de publication UTC. Réafficher ou republier la même révision officielle ne crée pas une nouvelle version ; restaurer puis publier un nouveau texte produit une nouvelle version. Une activation sur un contenu déjà public ne fabrique pas une date historique ni une acceptation : la première publication explicite en mode versionné crée la version officielle.

### Désactivation protégée
Une case cochée peut être décochée uniquement après un dialogue explicite de confirmation FR/EN, rappelant la fin du versionnement officiel pour les futures publications et de l'enregistrement des nouvelles acceptations. Le serveur doit exiger une confirmation explicite de la transition true vers false, contrôler les droits edit et publish, et refuser un état/génération périmé. Annuler ne modifie rien. Ne supprimer, réécrire, renuméroter ni rendre inaccessible au titulaire aucune version officielle ni preuve d'acceptation existante. Réactiver reprend le compteur précédent sans réutiliser les anciens numéros. Les documents déjà acceptés restent protégés même après désactivation, mise en corbeille ou retrait de publication. La purge physique doit respecter les dépendances de conservation.

### Acceptations
Contents conserve les versions officielles et les preuves liées à une acceptation explicite. L'acteur est établi côté serveur depuis le contexte authentifié ou par un contrat métier de confiance, jamais depuis un identifiant utilisateur libre envoyé par le client. Enregistrer l'identité du contenu, la langue exacte, la version officielle et la référence immuable au texte accepté, ainsi que l'horodatage UTC serveur. Le contrat de preuve doit couvrir les médias faisant partie du document et permettre la consultation autorisée de la version acceptée. Pas d'acceptation précochée, de preuve rétroactive, ni d'assimilation à une signature électronique qualifiée.

Le booléen active la capacité de versionnement et de traçabilité ; il n'impose pas de blocage global des utilisateurs à chaque publication. Les modules métier déterminent à quel moment une acceptation est nécessaire et quand une nouvelle acceptation est requise. L'intégration doit fonctionner sans dépendance obligatoire vers Users lorsque App est absent. GDPR reste propriétaire des consentements RGPD ; les acceptations contractuelles ne sont pas assimilées à ces consentements. Les durées de conservation et le traitement des comptes supprimés/anonymisés doivent être définis avec les règles métier et GDPR, avant toute purge. Pas de promesse universelle de conformité juridique.

### Qualification requise
Tests FR/EN et fallback EN, mode ordinaire, activation, publication directe atomique, version officielle distincte des brouillons, conservation après désactivation, annulation de confirmation, contrôle serveur de la confirmation et des ACL, conflits concurrents, reprise du compteur, preuve horodatée exacte, accès du titulaire et refus d'accès tiers, absence d'acceptation automatique, corbeille et conservation des médias. Quatre bases SQL, interfaces assemblées, CT locaux. Aucun changement de Core/Back métier, CLI ou Tooling. Ce document ne déclare aucune fonctionnalité livrée.

## EN

### Design decision
One `revision` boolean on the Contents identity, off by default and shared across translations, distinguishes ordinary content from officially versioned content. There is no second publication engine. Existing draft/published pointers, CAS, technical revisions, stable identities and URLs, media and exposure checks remain governed by ADRs 0001–0003.

Ordinary mode offers Save draft and Publish without user-facing revision numbers or history. Publishing a modified form must save and promote atomically under edit and publish permissions for the same principal. Failure leaves the previous public content intact. This decision introduces no purge of old revisions or Documents reservations; a separate retention policy and purge procedure require qualification.

Versioned mode exposes history. Official versions are distinct from technical revision numbers and advance for each newly published revision, not each draft save. Proposal: a counter per identity and locale, compatible with independent locale publication; each official version references the exact immutable revision and UTC publication date. Republishing the same official revision does not create another version; restoring and publishing a new revision creates a new version. Enabling versioning on already public content does not invent a historical publication date or acceptance: the first explicit versioned publication creates the official version.

### Protected deactivation
Unchecking the flag requires an explicit FR/EN confirmation explaining that future official versioning and recording of new acceptances will stop. The server requires explicit confirmation of a true-to-false transition, edit and publish permissions and a current state/generation. Cancel writes nothing. Existing official versions and acceptance evidence must never be deleted, rewritten, renumbered or made inaccessible to their holder by this action. Re-enabling continues the former counter without reusing numbers. Accepted documents remain protected after deactivation, trashing or withdrawal. Physical purge must respect retention dependencies.

### Acceptances
Contents retains official versions and explicit acceptance evidence. The actor is established server-side from authenticated context or a trusted business contract, never a freely supplied client user identifier. Record content identity, exact locale, official version, immutable accepted-text reference and server UTC timestamp. Evidence must cover media forming part of the accepted document and support authorized access to that version. No pre-ticked acceptance, retroactive evidence or claim of qualified electronic signature.

The flag enables versioning and acceptance tracking; it does not globally block users on every publication. Business modules determine where acceptance is required and when renewed acceptance is necessary. Integration must not require Users when App is absent. GDPR owns privacy consents; contractual acceptances are distinct. Retention and erased/anonymized-account handling must be defined with business rules and GDPR before purge. No universal legal-compliance claim.

### Required qualification
FR/EN and EN fallback, ordinary mode, activation, atomic direct publication, official version versus drafts, retention after disabling, cancellation, server confirmation and ACLs, concurrency conflicts, counter continuation, exact timestamped evidence, holder access and third-party denial, no automatic acceptance, trash and media retention. Four SQL databases, assembled interfaces, user local crash tests. No business logic changes to Core/Back, CLI or Tooling. This ADR does not claim delivery.

## Implementation progress / Avancement

FR : première passe, publication directe atomique des traductions existantes (pages, rubriques, contenus légaux et FAQ). Première création, booléen, versions officielles, acceptations et conservation protégée restent à implémenter. Qualification CI et CT en attente. EN: first pass, atomic direct publication for existing translations (pages, sections, legal content and FAQ). Initial creation, flag, official versions, acceptances and protected retention remain pending. CI and local qualification pending.

FR : deuxième passe serveur : booléen commun aux langues, CAS de politique, confirmation serveur, numéros officiels par identité/langue, horodatage UTC, conservation et refus du rollback destructif. Le CAS de politique avance à chaque publication afin de sérialiser les bascules et les publications interlangues. Interface et preuves encore à réaliser ; CI/CT en attente. EN: second server pass: shared flag, policy CAS, server confirmation, official per-identity/locale numbers, UTC timestamps, retention and destructive rollback rejection. Policy CAS advances on every publication to serialize toggles and cross-language publication. UI and acceptance evidence still pending; CI/CT pending.

FR : troisième passe, interface BO pour identités existantes, historique officiel uniquement, confirmation native de désactivation et statut de publication sans numéros techniques. Première création et acceptations restent à réaliser. EN: third pass adds BO controls for existing identities, official-only history, native disable confirmation and publication status without technical numbers. First creation and acceptance remain pending. CI/CT pending.

FR : quatrième passe, création initiale et nouvelle traduction publiables directement, choix local du mode à la création, application atomique des droits et de la politique. Les acceptations restent à implémenter ; CI/CT en attente. EN: fourth pass adds direct initial identity/locale publication, local policy choice on creation, atomic authorization and policy application. Acceptances remain pending; CI/CT pending.
