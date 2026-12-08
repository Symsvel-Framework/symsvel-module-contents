# Contents : administration / Administration

## FR

### Autorisations

Dans le BO, l'accès à Contenus dépend de `contents.list`. Les opérations d'édition exigent `contents.edit` ; publier, dépublier et modifier la diffusion exigent `contents.publish`. La présence d'un bouton ne constitue pas une autorisation : le serveur vérifie chaque action. Les langues actives ou en préouverture sont disponibles pour préparer un contenu ; seules les langues publiques peuvent être diffusées.

### Créer et publier

1. Dans Contenus, choisir Page, Rubrique, FAQ ou Contenu légal, puis Créer un contenu. Pour une identité fournie par un module, utiliser plutôt Contenus déclarés par les modules et Initialiser le contenu : cette action ne crée aucun texte.
2. Ajouter la langue et son slug (lettres minuscules ASCII, chiffres, tirets séparant les mots ; unique par langue). Le slug identifie la page dans cette langue. Modifier le slug d'une langue existante n'est pas proposé dans cette version.
3. Saisir le titre, le corps et, si nécessaire, le titre et la description SEO. L'éditeur visuel est adapté aux textes structurés simples ; le mode Source HTML reste disponible. Les éléments non autorisés sont assainis côté serveur. Les sélections visuelles traversant plusieurs blocs sont refusées.
4. Enregistrer le brouillon. Vérifier l'aperçu de la révision enregistrée. Un brouillon non publié n'altère pas la version publique.
5. Publier la version enregistrée.
6. Dans Diffusion publique, choisir Public pour App et/ou Front lorsque la destination est autorisée, puis Appliquer. Une publication n'est pas une diffusion implicite. La page libre est accessible à `/pages/{locale}/{slug}` sur l'interface concernée. L'ajout d'un lien dans Menus est une opération distincte.

Les réglages de diffusion concernent le contenu par interface, pas une langue particulière. Chaque langue possède cependant ses propres révisions et sa publication indépendante. Ne pas compter sur un texte d'une autre langue si la traduction exacte n'est pas publiée. Les métadonnées SEO sont rendues côté navigateur ; le référencement serveur et les véritables statuts HTTP de toutes les pages statiques ne sont pas garantis.

### FAQ et documents

Pour une FAQ, ajouter les questions et réponses en texte simple, les réordonner puis enregistrer. La limite est de 100 entrées, 500 octets par question et 8 000 par réponse, avec une limite globale du HTML généré de 20 000 octets. L'ancien HTML d'une FAQ non structurée reste consultable dans l'historique.

Pour joindre un document, importer un fichier ou choisir un document déjà disponible pour ce contenu et cette langue. Les formats autorisés sont JPEG, PNG, GIF, WebP, AVIF, PDF et texte simple, au maximum 10 Mio par fichier et 50 pièces jointes par révision. Consulter l'aperçu ou télécharger depuis le visualiseur natif. Enregistrer ensuite le brouillon pour associer les documents à la révision. Le retrait d'un lien ne supprime pas le fichier ni ses liens historiques. La diffusion ne donne jamais une URL directe vers le stockage privé. Les images intégrées au corps et la purge des imports abandonnés ne sont pas proposées.

### Historique et retrait

Consulter une ancienne révision et choisir Restaurer comme nouveau brouillon, puis confirmer. Les données de la révision historique sont conservées et la publication reste inchangée. Enregistrer/publier selon le besoin. Une modification concurrente peut provoquer un conflit ; recharger la version enregistrée avant de reprendre (les modifications locales non enregistrées sont perdues).

Dépublier puis Confirmer la dépublication retire uniquement la publication de la langue courante sur toutes les destinations. Les liens publics vers ses pièces jointes cessent de fonctionner, le brouillon existant ou la dernière publication reste disponible et l'historique n'est pas supprimé. Une republication explicite peut réactiver les anciens liens correspondants. Masqué retire au contraire la diffusion de toutes les langues dans une destination précise.

### Politique de confidentialité

Initialiser l'identité `gdpr.privacy_policy` fournie par GDPR, rédiger le texte approprié à chaque langue, publier et autoriser la destination. La route `/privacy` affiche le texte publié exact lorsqu'il est disponible et conserve les commandes de consentement et le contact GDPR. Sans publication disponible, elle conserve les textes historiques du module ; une indisponibilité technique est signalée. Ne pas utiliser la dépublication comme moyen de supprimer ces informations historiques. La lecture ou la publication ne vaut ni acceptation de CGU/CGV ni consentement aux traceurs. Le responsable du site reste responsable du texte légal.

## EN

### Permissions

BO Contents requires `contents.list`. Editing requires `contents.edit`; publishing, withdrawing and changing exposure require `contents.publish`. A visible control is not an access grant: the server checks every operation. Active and pre-open languages can be prepared; only public languages can be exposed.

### Create and publish

1. In Contents, select Page, Section, FAQ or Legal content and create content. For a module-owned identity, use Module-declared contents and Initialize content instead; this creates no text.
2. Add the language and slug (lowercase ASCII letters, digits and hyphens separating words; unique within the language). Changing an existing language's slug is not available in this version.
3. Enter title, body and optional SEO title/description. Use the visual editor for simple structured text or switch to HTML source. Unsupported HTML is sanitized on the server. Visual selections spanning multiple blocks are rejected.
4. Save the draft and inspect the saved revision preview. An unpublished draft never replaces the public version.
5. Publish the saved revision.
6. Under public exposure, choose Public for eligible App and/or Front destinations and apply. Publication does not imply exposure. A free page is accessible at `/pages/{locale}/{slug}` on the corresponding interface. Adding a Menus link is separate.

Exposure applies to content per interface, not per language. Each language has independent revisions and publication. Do not rely on another language's text when the exact translation is unpublished. SEO metadata is rendered in the browser; server-side SEO and accurate HTTP statuses for all static pages are not guaranteed.

### FAQ and documents

For FAQ, add and reorder plain-text questions and answers before saving. Limits: 100 entries, 500 bytes per question and 8,000 per answer, with a 20,000-byte generated HTML limit. Legacy unstructured FAQ HTML remains inspectable in history.

Upload or select a document already available for this content and language. JPEG, PNG, GIF, WebP, AVIF, PDF and plain text are allowed, up to 10 MiB per file and 50 attachments per revision. Inspect or download in the native viewer, then save the draft to associate documents with the revision. Detaching a link never deletes the file or historical links. Exposure never reveals a direct private storage URL. Inline body images and abandoned-upload cleanup are not available.

### History and withdrawal

Inspect an older revision and choose Restore as new draft, then confirm. The historical revision and current publication remain unchanged. Save/publish as appropriate. Concurrent editing may cause a conflict; reload the saved version before resuming (unsaved local edits will be lost).

Unpublish and confirm to withdraw only the current language on every destination. Its public attachment links stop resolving, the existing draft or last publication remains available and history is retained. Explicit republication can reactivate corresponding old links. Hidden instead withdraws all languages from one destination.

### Privacy policy

Initialize GDPR's `gdpr.privacy_policy` identity, author the appropriate text for each language, publish and enable exposure. The `/privacy` route displays the exact available published text and retains GDPR consent controls and contact. Without an available publication, legacy module text remains; technical unavailability is signaled. Withdrawal does not remove this historical information. Reading or publishing does not constitute legal terms acceptance or tracking consent. The site operator remains responsible for legal wording.


## Hiérarchie rédactionnelle / Editorial hierarchy

FR : fondation du nouveau BO. Le type technique `section` représente une rubrique, `page` un article. Un article sans parent est solo. Une rubrique peut contenir des articles et des sous-rubriques ; seules les rubriques libres peuvent être parents. Les FAQ, légaux et identités déclarées restent indépendants. Une migration additive crée `symsvel_content_positions` (identité, parent, position, clés étrangères) et la table de génération `symsvel_content_structure`, sans altérer la table des identités référencée par les révisions. Une identité sans ligne de position est une racine implicite à la position zéro ; le premier réordonnancement matérialise les positions. Les anciennes identités restent à la racine, triées par position puis ID ; aucun texte, slug, lien Menus ou état de publication n'est modifié. Les positions sont distinctes par parent et type, communes à toutes les langues. GET /apibo/contents/structure?kind=section|page|faq|legal&parent_id=...&after=... renvoie generation/items/next, 100 entrées maximum ; parent absent = racine. POST /apibo/contents accepte parent_id facultatif. PUT /apibo/contents/{id}/structure attend parent_id, before (ID frère ou null pour fin), generation. Écriture transactionnelle CAS globale, refus des cycles, parents invalides, identités déclarées et conflits. GET detail ajoute parent_id, breadcrumbs et structure_generation ; le catalogue historique paginé consommé par Menus reste inchangé. ACL natives list/edit. La diffusion publique et les révisions restent inchangées à ce lot ; aucun héritage de diffusion n'est introduit avant qualification spécifique. L'interface actuelle reste disponible jusqu'au lot BO.

EN: foundation for the new administration. Technical kind `section` represents a section and `page` an article; a parentless article is standalone. Free sections may contain articles and subsections; only free sections are parents. FAQ, legal and declared identities remain independent. Additive migration creates symsvel_content_positions (identity, parent, position, foreign keys) and the symsvel_content_structure generation table without altering the identity table referenced by revisions. An identity without a position row is an implicit root at position zero; the first reorder materializes positions. Existing identities remain at root, sorted by position then ID; no text, slug, Menus link or publication state changes. Positions are separate per parent and kind and shared across languages. GET /apibo/contents/structure?kind=section|page|faq|legal&parent_id=...&after=... returns generation/items/next, at most 100 entries; omit parent for root. POST /apibo/contents accepts optional parent_id. PUT /apibo/contents/{id}/structure expects parent_id, before (sibling ID or null for end), generation. Transactional global CAS rejects cycles, invalid parents, declared identities and stale writes. Detail adds parent_id, breadcrumbs and structure_generation; the existing paginated Menus catalogue remains unchanged. Native list/edit ACLs. Public exposure and revision semantics are unchanged in this lot; no exposure inheritance until separately qualified. Existing UI remains available until the BO lot.


## Navigation éditoriale BO / BO editorial navigation

FR : onglets racine Rubriques, Articles solos, FAQ, Légaux et Déclarés. Les rubriques ont trois onglets Informations, Sous-rubriques, Articles, avec fil d'Ariane et création dans le parent courant. Les collections utilisent l'API paginée de structure et le CAS ; le dépôt se fait directement sur le haut/bas d'une ligne, avec alternative clavier. Une fin de page partielle ne vaut pas fin de collection. La navigation est bloquée si la révision courante a des modifications non enregistrées. GET /apibo/contents/context fournit les langues administrables, le réglage multilingual réel et les capacités edit/publish, sous ACL list. Le BO réutilise AdminLanguageBar et le store de langue d'édition ; la langue principale configurée est utilisée en mode monolingue, sans bandeau. Une langue sans révision est créée explicitement avec son slug, jamais remplacée par une autre langue. Le catalogue Menus, les révisions, la diffusion et les documents restent compatibles. Cette passe ne fournit pas encore le déplacement entre parents, le sélecteur Menus ni la couverture ; ils sont qualifiés séparément.

EN: root tabs for Sections, Standalone articles, FAQ, Legal and Declared. Sections have Information, Subsections and Articles tabs with breadcrumbs and creation in the current parent. Collections use paginated structure API and CAS; drag directly onto row top/bottom with keyboard alternative. A partial page end is not a collection end. Unsaved revision changes block navigation. GET /apibo/contents/context returns administrable languages, actual multilingual setting and edit/publish capabilities under list ACL. BO reuses AdminLanguageBar and the editing language store; single-language mode uses the configured primary without a banner. Missing language versions are explicitly created with their slug, never replaced by another language. Menus catalogue, revisions, exposure and documents remain compatible. Cross-parent moves, Menus selector and cover are not yet provided by this pass and will be qualified separately.

FR : les capacités natives désactivent également les contrôles de modification pour les lecteurs et les contrôles de publication sans droit publish. Le test navigateur de collection vérifie les titres de la langue éditée, l'ancre CAS et les contrôles en lecture seule. EN: native capabilities also disable editing controls for readers and publication controls without publish permission. The browser collection test checks exact editorial titles, the CAS anchor and read-only controls.


FR : le formulaire d'information permet de déplacer une rubrique ou un article vers une autre rubrique ou la racine, en fin de collection, via un sélecteur paginé de destination. La branche source est exclue de la navigation ; le serveur contrôle à nouveau le parent et la génération. Une modification concurrente impose le rechargement. L'ordre entre frères reste géré par les poignées. Le composant ContentMenuSelector est découvert par glob natif optionnel et rendu après un probe list Menus réussi pour les rubriques libres, articles solos et contenus légaux libres. Le stockage des liens et leur sauvegarde restent exclusivement dans Menus, indépendants du brouillon, de la langue et de la position éditoriale ; aucune dépendance Composer circulaire. Le composant est disponible dès l'identité créée. Les articles rattachés ne proposent pas de nouvelles associations directes dans ce formulaire. La CI construit le BO avec et sans Menus.

EN: the information form moves a section or article to another section or root, appending to the collection through a paginated destination picker. The source branch is excluded from browsing; the server rechecks the parent and generation. Concurrent changes require a reload. Sibling order remains managed by handles. ContentMenuSelector is discovered through an optional native glob and rendered after a successful Menus list probe for free sections, standalone articles and free legal content. Membership storage and saving belong exclusively to Menus, independently of draft, locale and editorial position; no circular Composer dependency. The component is available as soon as the identity exists. Attached articles do not offer new direct memberships in this form. CI builds BO with and without Menus.

FR : les tests Chromium de destination contrôlent l'exclusion de la branche source, la navigation et la génération soumise, le refus d'une lecture concurrente et le retour à la racine. EN: Chromium destination tests verify source-branch exclusion, browsing and submitted generation, stale snapshot rejection and return to root.

FR : le composant optionnel est résolu via les valeurs du glob exact ; un glob vide produit explicitement undefined, sans import obligatoire ni assertion de type. EN: the optional component is resolved through the exact glob values; an empty glob explicitly produces undefined, without a mandatory import or type assertion.


FR : l'édition HTML est désormais déléguée à la primitive native BO RichTextEditor (barre d'outils, mode visuel et mode source, dictionnaires système). Contents ne conserve que la valeur et ses règles éditoriales : droits, brouillon, assainissement serveur, publication, historique et pièces jointes. Les tests de la frontière DOM et des modes sont portés par le BO hôte ; la CI Contents assemble sa version qualifiée. EN: HTML editing is delegated to the native BO RichTextEditor primitive (toolbar, visual/source modes, system dictionaries). Contents owns only the value and editorial rules: permissions, draft, server sanitization, publication, history and attachments. DOM boundary and editor mode tests belong to the BO host; Contents CI assembles its qualified version.


## Couverture versionnée / Revision-scoped cover

FR : une couverture facultative de rubrique ou d'article référence une image raster privée de l'inventaire Documents du même contenu et de la même langue. La migration additive crée symsvel_content_revision_covers avec FK restrictives vers la révision et l'upload. Aucun fichier n'est déplacé ou copié. PUT draft accepte cover_id (omission = conservation, null = retrait, ID = remplacement) ; l'écriture se fait dans le CAS de la révision, et la restauration reprend la référence historique. Une couverture est indépendante des pièces jointes. Les lectures BO exposent cover et cover_id ; les lectures publiques exposent uniquement cover de la révision publiée. GET /apiopen/contents/{scope}/{locale}/id/{id}/revisions/{revision}/cover/{upload} revérifie scope, langue, publication exacte, propriétaire et MIME raster, puis utilise privatePreview de Documents, no-store et CORP cross-origin seulement pour cette réponse publique. Aucun SVG, PDF, URL CDN directe ni HTML actif. Une dépublication ou un remplacement révoque les anciennes URL ; des octets déjà reçus ne peuvent être rappelés. Tests de propriété, type, CAS, historique, publication, révocation et en-têtes. L'intégration BO/App/Front et les contrôles HTTP assemblés restent à qualifier.

EN: an optional section or article cover references a private raster image in the Documents inventory of the same content and locale. Additive migration creates symsvel_content_revision_covers with restrictive revision/upload FKs. No bytes are moved or copied. PUT draft accepts cover_id (omission preserves, null removes, ID replaces) within revision CAS; restore copies the historic reference. Covers are independent of attachments. BO reads expose cover and cover_id; public reads only expose the published revision cover. GET /apiopen/contents/{scope}/{locale}/id/{id}/revisions/{revision}/cover/{upload} rechecks scope, locale, exact publication, ownership and raster MIME, then uses Documents privatePreview, no-store and cross-origin CORP only on this public response. No SVG, PDF, direct CDN URL or active HTML. Withdrawal or replacement revokes old URLs; already received bytes cannot be recalled. Ownership, type, CAS, history, publication, revocation and header tests. BO/App/Front integration and assembled HTTP checks remain to be qualified.
