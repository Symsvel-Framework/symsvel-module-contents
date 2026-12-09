<script lang="ts">
  import { onMount, type Component } from 'svelte';
  import { boApi, boApiBlob } from '../../../../api/session';
  import DocumentUploader from '../../../documents/DocumentUploader.svelte';
  import DocumentSelector from '../../../documents/DocumentSelector.svelte';
  import DocumentViewer from '../../../documents/DocumentViewer.svelte';
  import type { DocumentItem } from '../../../documents/types';
  import { uiLanguage, translationLanguage, setTranslationLanguage } from '../../../../api/locales';
  import AdminLanguageBar from '../../../../components/AdminLanguageBar.svelte';
  import EditorialCollection from '../../EditorialCollection.svelte';
  import EditorialDestination from '../../EditorialDestination.svelte';
  import Button from '../../../../components/Button.svelte';
  import Alert from '../../../../components/Alert.svelte';
  import Modal from '../../../../components/Modal.svelte';
  import RichTextEditor from '../../../../components/RichTextEditor.svelte';
  import { kinds, scopes, label, definitionLabel, contentTitle, errorKey, editingLanguage, coverTypes, isCoverImage, type Kind, type Scope, type Structure, type Definition, type Detail, type LocaleRow, type Revision, type HistoryRow, type FaqItem, type Attachment, type EditorialContext } from '../../presentation';

  const menuComponents=import.meta.glob<Component<{contentId:string|null;disabled?:boolean}>>('../../../menus/ContentMenuSelector.svelte',{eager:true,import:'default'});
  // A Vite glob can be empty even though its inferred index signature is non-optional.
  const MenuSelector=Object.values(menuComponents).at(0);
  let menuReadable=$state(false);
  let moving=$state(false);
  let collection = $state<Structure>({generation:0,items:[],next:null});
  let rootTab = $state<Kind|'declared'>('section');
  let detailTab = $state<'info'|'section'|'page'>('info');
  let editLocale = $state('');
  let context = $state<EditorialContext>({languages:[],multilingual:false,canEdit:false,canPublish:false});
  let contextReady = $state(false);
  let definitions = $state<Definition[]>([]);
  let detail = $state<Detail | null>(null);
  let current = $state<LocaleRow | null>(null);
  let saved = $state<Revision | null>(null);
  let historyRows = $state<HistoryRow[]>([]);
  let inspected = $state<Revision | null>(null);
  let restorePending = $state(false);
  let unpublishPending = $state(false);
  let faqItems = $state<FaqItem[]>([]);
  let attached = $state<Attachment[]>([]);
  let coverId = $state<string|null>(null);
  let cover = $state<Attachment|null>(null);
  const supportsCover = $derived(detail?.kind==='section'||detail?.kind==='page');
  let available = $state<Attachment[]>([]);
  let documentCursor = $state<string|null>(null);
  let previewDocument = $state<Attachment|null>(null);
  const maxDocumentBytes = 10*1024*1024;
  const coverAccept = coverTypes.join(',');
  const documentAccept = coverAccept+',application/pdf,text/plain';
  const faqValid = $derived(faqItems.length > 0 && faqItems.every(item => item.question.trim() && item.answer.trim()));
  let form = $state({ title: '', body: '', seo_title: '', seo_description: '' });
  let exposureChoice = $state<Record<Scope, 'hidden' | 'public'>>({app:'hidden',front:'hidden'});
  let slug = $state('');
  let busy = $state(false);
  let error = $state('');
  let notice = $state(false);
  const t = $derived((key: string) => label($uiLanguage, key));
  const dirty = $derived(context.canEdit && current !== null && (form.title !== (saved?.title ?? '') || form.body !== (saved?.body ?? '') || form.seo_title !== (saved?.seo_title ?? '') || form.seo_description !== (saved?.seo_description ?? '') || (detail?.kind === 'faq' && JSON.stringify(faqItems) !== JSON.stringify(saved?.faq_items ?? [])) || coverId !== (saved?.cover_id??null) || JSON.stringify(attached.map(item=>item.id)) !== JSON.stringify((saved?.attachments??[]).map(item=>item.id))));

  async function run(operation: () => Promise<void>): Promise<void> {
    if (busy) return;
    busy = true; error = ''; notice = false;
    try { await operation(); } catch (cause) { error = errorKey(cause); }
    finally { busy = false; }
  }
  async function list(kind:Kind,parent:string|null,after:string|null=null) {
    if(!after)collection={generation:0,items:[],next:null};
    const query=new URLSearchParams({kind});
    if(parent)query.set('parent_id',parent);
    if(after)query.set('after',after);
    const result=(await boApi<{data:Structure}>('/apibo/contents/structure?'+query)).data;
    if(after&&result.generation!==collection.generation){
      collection={generation:0,items:[],next:null};
      await list(kind,parent);
      error='errors.conflict';
      return;
    }
    collection=after?{...result,items:[...collection.items,...result.items]}:result;
  }
  async function root(value:Kind|'declared'=rootTab) {
    rootTab=value;
    moving=false;
    detail=null;current=null;saved=null;detailTab='info';
    if(value==='declared')await loadDefinitions();else await list(value,null);
  }
  async function showTab(value:'info'|'section'|'page') {
    if(!detail||dirty)return;
    detailTab=value;moving=false;
    if(value!=='info')await list(value,detail.id);
  }
  async function back() {
    if(detail?.parent_id){
      const parent=detail.parent_id;
      const child=detail.kind==='section'?'section':'page';
      await open(parent);
      await showTab(child);
    }else await root(detail?.content_key?'declared':detail?.kind??rootTab);
  }
  async function move(id:string,kind:Kind,parent:string|null,before:string|null,generation:number) {
    await boApi('/apibo/contents/'+id+'/structure',{method:'PUT',body:JSON.stringify({parent_id:parent,before,generation})});
    await list(kind,parent);
    notice=true;
  }
  async function relocate(parent:string|null,generation:number) {
    if(!detail||dirty||!context.canEdit||detail.content_key||!['section','page'].includes(detail.kind))return;
    if(parent===detail.parent_id){moving=false;return;}
    await boApi('/apibo/contents/'+detail.id+'/structure',{method:'PUT',body:JSON.stringify({parent_id:parent,before:null,generation})});
    moving=false;await reload();notice=true;
  }
  async function initialize() {
    context=(await boApi<{data:EditorialContext}>('/apibo/contents/context')).data;
    editLocale=editingLanguage(context,$translationLanguage,$uiLanguage);
    setTranslationLanguage(editLocale||null);
    contextReady=true;
    if(MenuSelector){try{await boApi('/apibo/menus');menuReadable=true;}catch{menuReadable=false;}}
    await root();
  }
  async function chooseLanguage(value:string) {
    if(!context.multilingual||dirty||!context.languages.some(row=>row.iso_code===value))return;
    editLocale=value;setTranslationLanguage(value);slug='';
    if(detail)await selectLocale(detail.locales.find(row=>row.locale===value)??null);
  }
  async function loadDefinitions() {
    definitions=(await boApi<{data:Definition[]}>('/apibo/contents/definitions')).data;
  }
  async function provision(definition:Definition) {
    const result=await boApi<{data:{id:string}}>('/apibo/contents/definitions/'+encodeURIComponent(definition.key)+'/provision',{method:'POST'});
    await loadDefinitions();
    await open(result.data.id);
    notice=true;
  }
  async function loadDetail(id: string) {
    const response = await boApi<{data: Detail}>('/apibo/contents/' + id);
    detail = response.data;
    exposureChoice = {app: detail.exposure.app.visibility, front: detail.exposure.front.visibility};
    return detail;
  }
  async function selectLocale(row: LocaleRow|null) {
    // Clear the previous locale before awaiting: a failed load must not expose stale editable state.
    current = null; saved = null; historyRows = []; inspected = null; restorePending = false; unpublishPending = false; faqItems = []; attached=[]; coverId=null; cover=null; available=[]; documentCursor=null; previewDocument=null;
    form = { title:'', body:'', seo_title:'', seo_description:'' };
    if(!row)return;
    const revision = row.draft_revision ?? row.published_revision;
    if (revision !== null && detail) {
      saved = (await boApi<{data: Revision}>(`/apibo/contents/${detail.id}/${row.locale}/revisions/${revision}`)).data;
      form = { title:saved.title, body:saved.body, seo_title:saved.seo_title, seo_description:saved.seo_description };
      faqItems = (saved.faq_items ?? []).map(item=>({...item}));
      attached = (saved.attachments ?? []).map(item=>({...item}));
      coverId=saved.cover_id??null;
      cover=saved.cover??null;
    }
    current = row;
    await loadHistory();
    await loadDocuments();
  }
  async function open(id: string) {
    current = null; saved = null; detail = null;
    form = { title:'', body:'', seo_title:'', seo_description:'' };
    detailTab='info';slug='';moving=false;
    const loaded = await loadDetail(id);
    await selectLocale(loaded.locales.find(row=>row.locale===editLocale)??null);
  }
  async function reload() {
    if (!detail) return;
    current = null;
    const loaded = await loadDetail(detail.id);
    await selectLocale(loaded.locales.find(item=>item.locale===editLocale)??null);
  }
  function documentPath(id:string,locale:string) {
    return `/apibo/contents/${id}/${locale}/documents`;
  }
  async function loadDocuments(after:string|null=null) {
    if(!detail||!current)return;
    const result=(await boApi<{data:Attachment[]}>(documentPath(detail.id,current.locale)+(after?'?after='+encodeURIComponent(after):''))).data;
    available=after?[...available,...result]:result;
    documentCursor=result.length===100?result[99].id:null;
  }
  function attach(item:DocumentItem) {
    const candidate=available.find(doc=>doc.id===item.id);
    if(context.canEdit && candidate && attached.length<50 && !attached.some(doc=>doc.id===candidate.id))attached=[...attached,candidate];
  }
  function chooseCover(item:DocumentItem) {
    const candidate=available.find(doc=>doc.id===item.id);
    if(!context.canEdit||!supportsCover||!candidate||!isCoverImage(candidate))return;
    if(previewDocument?.id===coverId)previewDocument=null;
    cover=candidate;coverId=candidate.id;
  }
  function removeCover() {
    if(!context.canEdit||!supportsCover)return;
    if(previewDocument?.id===coverId)previewDocument=null;
    cover=null;coverId=null;
  }
  async function uploadDocument(file:File,asCover=false) {
    if(busy||!context.canEdit||!detail||!current||(asCover&&!supportsCover))throw new Error(errorKey(null));
    busy=true;error='';notice=false;
    try {
      const data=new FormData();data.append('file',file);
      const result=(await boApi<{data:Attachment}>(documentPath(detail.id,current.locale),{method:'POST',body:data})).data;
      available=[result,...available.filter(item=>item.id!==result.id)];
      if(asCover){
        if(!isCoverImage(result))throw new Error(errorKey(null));
        chooseCover(result);
      }else attach(result);
      // Refresh the first page to keep cursor ordering canonical.
      await loadDocuments();
    } catch(cause) {error=errorKey(cause);throw cause;}
    finally {busy=false;}
  }
  function preview(item:Attachment) {previewDocument=item;}
  async function loadPreview(item:DocumentItem,signal:AbortSignal) {
    if(!detail||!current)throw new Error('Unavailable');
    return boApiBlob(documentPath(detail.id,current.locale)+'/'+item.id+'/preview',{maxBytes:maxDocumentBytes,mimeType:item.mimeType},{signal,skipLocales:true});
  }
  async function downloadDocument(item:DocumentItem) {
    if(!detail||!current)throw new Error('Unavailable');
    const owner=detail.id,locale=current.locale;
    const blob=await boApiBlob(documentPath(owner,locale)+'/'+item.id+'/download',{maxBytes:maxDocumentBytes,mimeType:'application/octet-stream'},{skipLocales:true});
    if(detail?.id!==owner||current?.locale!==locale||blob.size!==item.size)throw new Error('Unavailable');
    const url=URL.createObjectURL(blob);
    const link=document.createElement('a');
    link.href=url;link.download=item.originalName;
    document.body.append(link);
    try{link.click();}finally{link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);}
  }
  async function loadHistory(before: number | null = null) {
    if (!detail || !current) return;
    const result = await boApi<{data:HistoryRow[]}>(`/apibo/contents/${detail.id}/${current.locale}/history` + (before === null ? '' : '?before=' + before));
    historyRows = result.data;
  }
  async function inspect(revision: number) {
    if (!detail || !current) return;
    inspected = null; restorePending = false;
    inspected = (await boApi<{data:Revision}>(`/apibo/contents/${detail.id}/${current.locale}/revisions/${revision}`)).data;
  }
  async function restore() {
    if (!detail || !current || !context.canEdit || !inspected || !restorePending || dirty) return;
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/restore`, {method:'POST',body:JSON.stringify({generation:current.generation,revision:inspected.revision})});
    await reload(); notice = true;
  }
  async function create(kind:Kind,parent:string|null) {
    if(!context.canEdit)return;
    const result = await boApi<{data:{id:string}}>('/apibo/contents', { method:'POST', body:JSON.stringify({kind,parent_id:parent}) });
    await open(result.data.id); notice = true;
  }
  async function addLocale() {
    if (!detail || !editLocale || !context.canEdit) return;
    await boApi('/apibo/contents/' + detail.id + '/locales', { method:'POST', body:JSON.stringify({locale:editLocale, slug}) });
    const loaded = await loadDetail(detail.id);
    slug = '';
    await selectLocale(loaded.locales.find(item=>item.locale===editLocale)??null);
    notice = true;
  }
  function moveFaq(index:number,direction:-1|1) {
    const next=index+direction;
    if(!context.canEdit||next<0||next>=faqItems.length)return;
    const copy=[...faqItems];
    [copy[index],copy[next]]=[copy[next],copy[index]];
    faqItems=copy;
  }
  async function save() {
    if (!detail || !current || !context.canEdit) return;
    const faq=detail.kind==='faq';
    const payload=faq?{generation:current.generation,title:form.title,items:faqItems,seo_title:form.seo_title,seo_description:form.seo_description}:{generation:current.generation,...form};
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/${faq?'faq-draft':'draft'}`, { method:'PUT', body:JSON.stringify({...payload,attachments:attached.map(item=>item.id),...(supportsCover?{cover_id:coverId}:{})}) });
    await reload(); notice = true;
  }
  async function publish() {
    if (!detail || !current || !context.canPublish || current.draft_revision === null || dirty) return;
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/publish`, { method:'POST', body:JSON.stringify({generation:current.generation,draft_revision:current.draft_revision}) });
    await reload(); notice = true;
  }
  async function unpublish() {
    if (!detail || !current || !context.canPublish || current.published_revision === null || dirty || !unpublishPending) return;
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/unpublish`,{method:'POST',body:JSON.stringify({generation:current.generation,published_revision:current.published_revision})});
    await reload(); notice=true;
  }
  async function changeExposure(scope: Scope) {
    if (!detail||!context.canPublish) return;
    await boApi(`/apibo/contents/${detail.id}/exposure/${scope}`, {method:'PUT',body:JSON.stringify({generation:detail.exposure[scope].generation,visibility:exposureChoice[scope]})});
    await loadDetail(detail.id); notice = true;
  }
  onMount(() => { void run(initialize); });
</script>

<svelte:head><title>{t('title')}</title></svelte:head>
<div class="page">
  <header><h1>{t('title')}</h1><p>{t('intro')}</p></header>
  {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
  {#if notice}<Alert kind="success">{t('saved')}</Alert>{/if}
  {#if !contextReady}
    <p>{t(busy?'loading':'errors.unavailable')}</p>
    <Button variant="secondary" disabled={busy} onclick={()=>run(initialize)}>{t('refresh')}</Button>
  {:else}
    {#if context.multilingual}
      <AdminLanguageBar value={editLocale} languages={context.languages} onChange={value=>run(()=>chooseLanguage(value))} disabled={busy||dirty||moving}/>
    {/if}
    {#if !detail}
      <nav class="actions tabs" aria-label={t('title')}>
        {#each [...kinds,'declared'] as value}
          <Button variant={rootTab===value?'primary':'secondary'} aria-pressed={rootTab===value} disabled={busy} onclick={()=>run(()=>root(value as Kind|'declared'))}>{t('collections.'+value)}</Button>
        {/each}
      </nav>
      {#if rootTab==='declared'}
        <section class="panel"><h2>{t('declared')}</h2><p>{t('declaredHint')}</p>
          {#each definitions as definition (definition.key)}
            <div class="entry"><span>{definitionLabel($uiLanguage,definition)}</span>
              <Button variant="secondary" disabled={busy||(!definition.id&&!context.canEdit)} onclick={()=>run(()=>definition.id?open(definition.id):provision(definition))}>{t(definition.id?'open':'provision')}</Button>
            </div>
          {/each}
          {#if !definitions.length}<p>{t('none')}</p>{/if}
        </section>
      {:else}
        <EditorialCollection {collection} kind={rootTab} parent={null} language={$uiLanguage} locale={editLocale} {busy} canEdit={context.canEdit}
          onOpen={id=>run(()=>open(id))} onCreate={()=>run(()=>create(rootTab as Kind,null))}
          onRefresh={()=>run(()=>list(rootTab as Kind,null))} onMore={()=>run(()=>list(rootTab as Kind,null,collection.next))}
          onMove={(id,before,generation)=>run(()=>move(id,rootTab as Kind,null,before,generation))}/>
      {/if}
    {:else}
      <section class="panel">
        <nav class="actions breadcrumbs" aria-label={t('breadcrumb')}>
          <Button variant="secondary" disabled={busy||dirty||moving} onclick={()=>run(()=>root(detail?.content_key?'declared':detail?.kind==='section'||detail?.parent_id?'section':detail?.kind??rootTab))}>{t('title')}</Button>
          {#each detail.breadcrumbs as ancestor (ancestor.id)}
            <span aria-hidden="true">/</span><Button variant="secondary" disabled={busy||dirty||moving} onclick={()=>run(()=>open(ancestor.id))}>{contentTitle(editLocale,ancestor)}</Button>
          {/each}
          <span aria-hidden="true">/</span><strong>{form.title||detail.content_key||t('kinds.'+detail.kind)}</strong>
        </nav>
        <div class="actions"><Button variant="secondary" disabled={busy||dirty||moving} onclick={()=>run(back)}>{t('back')}</Button>
          <h2>{t('kinds.'+detail.kind)}{#if form.title} : {form.title}{/if}</h2></div>
        {#if detail.kind==='section'&&!detail.content_key}
          <nav class="actions tabs" aria-label={t('sectionTabs')}>
            {#each ['info','section','page'] as value}
              <Button variant={detailTab===value?'primary':'secondary'} aria-pressed={detailTab===value} disabled={busy||dirty||moving} onclick={()=>run(()=>showTab(value as 'info'|'section'|'page'))}>{t('sectionTab.'+value)}</Button>
            {/each}
          </nav>
        {/if}
      </section>
      {#if detailTab!=='info'}
        <EditorialCollection {collection} kind={detailTab} parent={detail.id} language={$uiLanguage} locale={editLocale} {busy} canEdit={context.canEdit}
          onOpen={id=>run(()=>open(id))} onCreate={()=>run(()=>create(detailTab as Kind,detail!.id))}
          onRefresh={()=>run(()=>list(detailTab as Kind,detail!.id))} onMore={()=>run(()=>list(detailTab as Kind,detail!.id,collection.next))}
          onMove={(id,before,generation)=>run(()=>move(id,detailTab as Kind,detail!.id,before,generation))}/>
      {:else}
        {#if !detail.content_key&&(detail.kind==='page'||detail.kind==='section')}
          <section class="panel">
            <h2>{t('location')}</h2>
            <p>{detail.breadcrumbs.length?detail.breadcrumbs.map(row=>contentTitle(editLocale,row)).join(' / '):t('rootLocation')}</p>
            {#if moving}
              <EditorialDestination source={detail.id} sourceParent={detail.parent_id} generation={detail.structure_generation}
                language={$uiLanguage} locale={editLocale} {busy}
                onMove={(parent,generation)=>run(()=>relocate(parent,generation))} onCancel={()=>moving=false}/>
            {:else}
              <Button variant="secondary" disabled={busy||dirty||!context.canEdit} onclick={()=>moving=true}>{t('changeParent')}</Button>
            {/if}
          </section>
        {/if}
        {#if !moving}
        {#if !current}
          <section class="panel">
            <h2>{t('sectionTab.info')}</h2>
            <p>{t(editLocale?'missingTranslation':'noPrimary')}</p>
            {#if editLocale}
              <label>{t('slug')} <input bind:value={slug} maxlength="160" disabled={busy||!context.canEdit}/></label>
              <Button disabled={busy||!context.canEdit||!slug.trim()} onclick={()=>run(addLocale)}>{t('addLocale')}</Button>
            {/if}
          </section>
        {/if}
    {#if current}
      <section class="panel">
        <div class="actions"><strong>{t('draft')}: {current.draft_revision ?? '–'} · {t('published')}: {current.published_revision ?? t('notPublished')}</strong><Button variant="secondary" disabled={busy} onclick={() => run(reload)}>{t('reload')}</Button></div>
        <h2>{t('sectionTab.info')}</h2>
        <p>{t('slug')} : {current.slug}</p>
        <label>{t('titleField')} <input bind:value={form.title} disabled={busy||!context.canEdit} maxlength="255"/></label>
        {#if detail.kind==='faq'}
          <p>{t('faqHint')}</p>
          {#if saved && saved.faq_items===null}<Alert kind="error">{t('faqLegacy')}</Alert>{/if}
          {#each faqItems as item,index}
            <div class="panel">
              <label>{t('faqQuestion')} <input bind:value={item.question} maxlength="500" disabled={busy||!context.canEdit}/></label>
              <label>{t('faqAnswer')} <textarea bind:value={item.answer} maxlength="8000" rows="4" disabled={busy||!context.canEdit}></textarea></label>
              <div class="actions">
                <Button variant="secondary" disabled={busy||!context.canEdit||index===0} onclick={()=>moveFaq(index,-1)}>{t('faqUp')}</Button>
                <Button variant="secondary" disabled={busy||!context.canEdit||index===faqItems.length-1} onclick={()=>moveFaq(index,1)}>{t('faqDown')}</Button>
                <Button variant="secondary" disabled={busy||!context.canEdit} onclick={()=>faqItems=faqItems.filter((_,i)=>i!==index)}>{t('faqRemove')}</Button>
              </div>
            </div>
          {/each}
          <Button variant="secondary" disabled={busy||!context.canEdit||faqItems.length>=100} onclick={()=>faqItems=[...faqItems,{question:'',answer:''}]}>{t('faqAdd')}</Button>
        {:else}
        <RichTextEditor source={form.body} disabled={busy||!context.canEdit} label={t('body')} onChange={value=>form.body=value}/>
        <small>{t('bodyHint')}</small>
        {/if}
        <h2>{t('seo')}</h2>
        <label>{t('seoTitle')} <input bind:value={form.seo_title} maxlength="255" disabled={busy||!context.canEdit}/></label>
        <label>{t('seoDescription')} <textarea bind:value={form.seo_description} rows="3" maxlength="4096" disabled={busy||!context.canEdit}></textarea></label>
        {#if supportsCover}
          <section class="cover-field" aria-label={t('cover')}>
            <h2>{t('cover')}</h2>
            <p>{t('coverHint')}</p>
            {#if cover}
              <div class="entry"><span>{cover.originalName}</span><Button variant="secondary" disabled={busy} onclick={()=>preview(cover!)}>{t('viewCover')}</Button></div>
            {:else if coverId}<Alert kind="error">{t('coverUnavailable')}</Alert>
            {:else}<p>{t('noCover')}</p>{/if}
            {#if coverId}<Button variant="secondary" disabled={busy||!context.canEdit} onclick={removeCover}>{t('removeCover')}</Button>{/if}
            <DocumentUploader language={$uiLanguage} maxBytes={maxDocumentBytes} accept={coverAccept} disabled={busy||!context.canEdit} onUpload={file=>uploadDocument(file,true)}/>
            <h3>{t('chooseCover')}</h3>
            <DocumentSelector documents={available.filter(isCoverImage)} selectedId={coverId} language={$uiLanguage} disabled={busy||!context.canEdit} onSelect={chooseCover}/>
            {#if documentCursor}<Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadDocuments(documentCursor))}>{t('moreDocuments')}</Button>{/if}
          </section>
        {/if}
        <h2>{t('attachments')}</h2>
        <p>{t('attachHint')}</p>
        <DocumentUploader language={$uiLanguage} maxBytes={maxDocumentBytes} accept={documentAccept} disabled={busy||!context.canEdit||attached.length>=50} onUpload={file=>uploadDocument(file)}/>
        <h3>{t('availableDocuments')}</h3>
        <DocumentSelector documents={available.filter(item=>!attached.some(doc=>doc.id===item.id))} language={$uiLanguage} disabled={busy||!context.canEdit||attached.length>=50} onSelect={attach}/>
        {#if documentCursor}<Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadDocuments(documentCursor))}>{t('moreDocuments')}</Button>{/if}
        <h3>{t('attachedDocuments')}</h3>
        {#if attached.length===0}<p>{t('noAttachments')}</p>{/if}
        {#each attached as item (item.id)}
          <div class="entry">
            <span>{item.originalName}</span>
            <div class="actions">
              <Button variant="secondary" disabled={busy} onclick={()=>preview(item)}>{t('viewDocument')}</Button>
              <Button variant="secondary" disabled={busy||!context.canEdit} onclick={()=>{attached=attached.filter(doc=>doc.id!==item.id);if(previewDocument?.id===item.id)previewDocument=null;}}>{t('detach')}</Button>
            </div>
          </div>
        {/each}
        {#if dirty}<p>{t('unsaved')}</p>{/if}
        <div class="actions"><Button disabled={busy || !context.canEdit || !form.title.trim() || !dirty || (detail.kind==='faq' && !faqValid)} onclick={() => run(save)}>{t('save')}</Button><Button disabled={busy || !context.canPublish || dirty || current.draft_revision === null} onclick={() => run(publish)}>{t('publish')}</Button></div>
        {#if current.published_revision !== null}
          {#if unpublishPending}
            <p>{t('unpublishHint')}</p>
            <div class="actions">
              <Button disabled={busy||!context.canPublish||dirty} onclick={()=>run(unpublish)}>{t('confirmUnpublish')}</Button>
              <Button variant="secondary" disabled={busy} onclick={()=>unpublishPending=false}>{t('cancel')}</Button>
            </div>
          {:else}
            <Button variant="secondary" disabled={busy||!context.canPublish||dirty} onclick={()=>unpublishPending=true}>{t('unpublish')}</Button>
          {/if}
        {/if}
        <h2>{t('preview')}</h2>
        {#if saved}
          <article class="preview"><h3>{saved.title}</h3>{#if saved.cover}<p>{t('cover')}: {saved.cover.originalName} <Button variant="secondary" disabled={busy} onclick={()=>preview(saved!.cover!)}>{t('viewCover')}</Button></p>{/if}<!-- Server-sanitized saved revision only. -->{@html saved.body}</article>
        {:else}<p>{t('emptyRevision')}</p>{/if}
      </section>
      <section class="panel">
        <h2>{t('history')}</h2>
        <Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadHistory())}>{t('refresh')}</Button>
        {#if historyRows.length===0}<p>{t('noHistory')}</p>{/if}
        {#each historyRows as row (row.revision)}
          <div class="entry"><span>{t('revision')} {row.revision} · {row.title} · {row.created_at}</span><Button variant="secondary" disabled={busy} onclick={()=>run(()=>inspect(row.revision))}>{t('inspect')}</Button></div>
        {/each}
        {#if historyRows.length===50}<Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadHistory(historyRows[49].revision))}>{t('older')}</Button>{/if}
        {#if inspected}
          <article class="preview"><h3>{inspected.title}</h3>{@html inspected.body}
            {#if inspected.cover}<p>{t('cover')}: {inspected.cover.originalName} <Button variant="secondary" disabled={busy} onclick={()=>preview(inspected!.cover!)}>{t('viewCover')}</Button></p>{/if}
            {#if inspected.attachments.length}<h4>{t('attachments')}</h4><ul>{#each inspected.attachments as item (item.id)}<li>{item.originalName}</li>{/each}</ul>{/if}
          </article>
          {#if restorePending}
            <p>{t('restoreHint')}</p>
            <div class="actions"><Button disabled={busy||!context.canEdit||dirty} onclick={()=>run(restore)}>{t('confirmRestore')}</Button><Button variant="secondary" disabled={busy} onclick={()=>restorePending=false}>{t('cancel')}</Button></div>
          {:else}
            <Button disabled={busy||!context.canEdit||dirty} onclick={()=>restorePending=true}>{t('restore')}</Button>
          {/if}
        {/if}
      </section>
      <Modal open={previewDocument!==null} title={t('viewDocument')} onClose={()=>previewDocument=null}>
        {#if previewDocument}
          {#key previewDocument.id}
            <DocumentViewer document={previewDocument} language={$uiLanguage} maxPreviewBytes={maxDocumentBytes} loadPrivatePreview={loadPreview} onDownload={downloadDocument}/>
          {/key}
        {/if}
      </Modal>
    {/if}
    {#if MenuSelector&&menuReadable&&!detail.content_key&&(detail.kind==='section'||detail.kind==='page'||detail.kind==='legal')}
      <section class="panel">
        {#key detail.id}<MenuSelector contentId={detail.id} disabled={busy||moving||!context.canEdit}/>{/key}
        <small>{t('menuSaveSeparate')}</small>
        {#if detail.kind==='page'&&detail.parent_id!==null}<small>{t('attachedMenuHint')}</small>{/if}
      </section>
    {/if}
    <section class="panel">
      <h2>{t('exposure')}</h2>
      {#each scopes as scope}
        <div class="actions">
          <label>{t('scopes.'+scope)} <select bind:value={exposureChoice[scope]} disabled={busy || !context.canPublish || dirty}><option value="hidden">{t('hidden')}</option><option value="public" disabled={!detail.exposure[scope].eligible}>{t('public')}</option></select></label>
          {#if !detail.exposure[scope].eligible}<small>{t('ineligible')}</small>{/if}
          <Button disabled={busy || !context.canPublish || dirty || exposureChoice[scope] === detail.exposure[scope].visibility} onclick={() => run(() => changeExposure(scope))}>{t('apply')}</Button>
        </div>
      {/each}
    </section>
        {/if}
      {/if}
    {/if}
  {/if}
</div>

<style>
  .page { display:grid; gap:1rem; max-width:1100px; margin:auto; }
  .panel { display:grid; gap:1rem; padding:1.25rem; border:1px solid var(--bo-border); border-radius:14px; background:var(--bo-surface); }
  .tabs { gap:0.5rem; }
  .breadcrumbs { font-size:0.9rem; }
  .actions,.entry { display:flex; flex-wrap:wrap; align-items:center; gap:0.75rem; }
  .entry { justify-content:space-between; border-top:1px solid var(--bo-border); padding-top:0.75rem; overflow-wrap:anywhere; }
  label { display:grid; gap:0.3rem; }
  input,select,textarea { padding:0.5rem; border:1px solid var(--bo-border); border-radius:6px; background:var(--bo-surface); color:var(--bo-text); min-width:0; }
  textarea { width:100%; box-sizing:border-box; }
  .cover-field { display:grid; gap:0.75rem; border-block:1px solid var(--bo-border); padding-block:1rem; }
  .preview { overflow-wrap:anywhere; border:1px solid var(--bo-border); padding:1rem; }
</style>
