<script lang="ts">
  import { onMount } from 'svelte';
  import { boApi, boApiBlob } from '../../../../api/session';
  import DocumentUploader from '../../../documents/DocumentUploader.svelte';
  import DocumentSelector from '../../../documents/DocumentSelector.svelte';
  import DocumentViewer from '../../../documents/DocumentViewer.svelte';
  import type { DocumentItem } from '../../../documents/types';
  import { uiLanguage } from '../../../../api/locales';
  import Button from '../../../../components/Button.svelte';
  import Alert from '../../../../components/Alert.svelte';
  import VisualEditor from '../../VisualEditor.svelte';
  import { kinds, scopes, label, definitionLabel, contentTitle, errorKey, type Kind, type Scope, type ContentIdentity, type Definition, type Detail, type LocaleRow, type Revision, type HistoryRow, type FaqItem, type Attachment, type Language } from '../../presentation';

  let rows = $state<ContentIdentity[]>([]);
  let definitions = $state<Definition[]>([]);
  let languages = $state<Language[]>([]);
  let detail = $state<Detail | null>(null);
  let current = $state<LocaleRow | null>(null);
  let saved = $state<Revision | null>(null);
  let historyRows = $state<HistoryRow[]>([]);
  let inspected = $state<Revision | null>(null);
  let restorePending = $state(false);
  let unpublishPending = $state(false);
  let visualMode = $state(true);
  let faqItems = $state<FaqItem[]>([]);
  let attached = $state<Attachment[]>([]);
  let available = $state<Attachment[]>([]);
  let documentCursor = $state<string|null>(null);
  let previewDocument = $state<Attachment|null>(null);
  const maxDocumentBytes = 10*1024*1024;
  const documentAccept = 'image/jpeg,image/png,image/gif,image/webp,image/avif,application/pdf,text/plain';
  const faqValid = $derived(faqItems.length > 0 && faqItems.every(item => item.question.trim() && item.answer.trim()));
  let editor = $state<ReturnType<typeof VisualEditor>>();
  const formats = [['strong','bold'],['em','italic'],['u','underline'],['p','paragraph'],['h2','heading2'],['h3','heading3'],['h4','heading4'],['ul','bulletList'],['ol','numberedList'],['blockquote','quote'],['code','code']] as const;
  let form = $state({ title: '', body: '', seo_title: '', seo_description: '' });
  let exposureChoice = $state<Record<Scope, 'hidden' | 'public'>>({app:'hidden',front:'hidden'});
  let kind = $state<Kind>('page');
  let newLocale = $state('');
  let slug = $state('');
  let cursor = $state<string | null>(null);
  let busy = $state(false);
  let error = $state('');
  let notice = $state(false);
  const t = $derived((key: string) => label($uiLanguage, key));
  const dirty = $derived(current !== null && (form.title !== (saved?.title ?? '') || form.body !== (saved?.body ?? '') || form.seo_title !== (saved?.seo_title ?? '') || form.seo_description !== (saved?.seo_description ?? '') || (detail?.kind === 'faq' && JSON.stringify(faqItems) !== JSON.stringify(saved?.faq_items ?? [])) || JSON.stringify(attached.map(item=>item.id)) !== JSON.stringify((saved?.attachments??[]).map(item=>item.id))));

  async function run(operation: () => Promise<void>): Promise<void> {
    if (busy) return;
    busy = true; error = ''; notice = false;
    try { await operation(); } catch (cause) { error = errorKey(cause); }
    finally { busy = false; }
  }
  async function list(after: string | null = null) {
    const response = await boApi<{data: ContentIdentity[]}>('/apibo/contents' + (after ? '?after=' + encodeURIComponent(after) : ''));
    rows = response.data;
    cursor = rows.length === 100 ? rows[99].id : null;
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
  async function selectLocale(row: LocaleRow) {
    // Clear the previous locale before awaiting: a failed load must not expose stale editable state.
    current = null; saved = null; historyRows = []; inspected = null; restorePending = false; unpublishPending = false; faqItems = []; attached=[]; available=[]; documentCursor=null; previewDocument=null;
    form = { title:'', body:'', seo_title:'', seo_description:'' };
    const revision = row.draft_revision ?? row.published_revision;
    if (revision !== null && detail) {
      saved = (await boApi<{data: Revision}>(`/apibo/contents/${detail.id}/${row.locale}/revisions/${revision}`)).data;
      form = { title:saved.title, body:saved.body, seo_title:saved.seo_title, seo_description:saved.seo_description };
      faqItems = (saved.faq_items ?? []).map(item=>({...item}));
      attached = (saved.attachments ?? []).map(item=>({...item}));
    }
    current = row;
    await loadHistory();
    await loadDocuments();
  }
  async function open(id: string) {
    current = null; saved = null; detail = null;
    form = { title:'', body:'', seo_title:'', seo_description:'' };
    const loaded = await loadDetail(id);
    if (loaded.locales[0]) await selectLocale(loaded.locales[0]);
  }
  async function reload() {
    if (!detail) return;
    const locale = current?.locale;
    current = null;
    const loaded = await loadDetail(detail.id);
    const row = loaded.locales.find(item => item.locale === locale) ?? loaded.locales[0];
    if (row) await selectLocale(row);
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
    if(candidate && attached.length<50 && !attached.some(doc=>doc.id===candidate.id))attached=[...attached,candidate];
  }
  async function uploadDocument(file:File) {
    if(busy||!detail||!current)throw new Error('Unavailable');
    busy=true;error='';notice=false;
    try {
      const data=new FormData();data.append('file',file);
      const result=(await boApi<{data:Attachment}>(documentPath(detail.id,current.locale),{method:'POST',body:data})).data;
      available=[result,...available.filter(item=>item.id!==result.id)];
      attach(result);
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
    if (!detail || !current || !inspected || !restorePending || dirty) return;
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/restore`, {method:'POST',body:JSON.stringify({generation:current.generation,revision:inspected.revision})});
    await reload(); notice = true;
  }
  async function create() {
    const result = await boApi<{data:{id:string}}>('/apibo/contents', { method:'POST', body:JSON.stringify({kind}) });
    await open(result.data.id); notice = true;
  }
  async function addLocale() {
    if (!detail || !newLocale) return;
    await boApi('/apibo/contents/' + detail.id + '/locales', { method:'POST', body:JSON.stringify({locale:newLocale, slug}) });
    const target = newLocale;
    const loaded = await loadDetail(detail.id);
    newLocale = ''; slug = '';
    const row = loaded.locales.find(item => item.locale === target);
    if (row) await selectLocale(row);
    notice = true;
  }
  function moveFaq(index:number,direction:-1|1) {
    const next=index+direction;
    if(next<0||next>=faqItems.length)return;
    const copy=[...faqItems];
    [copy[index],copy[next]]=[copy[next],copy[index]];
    faqItems=copy;
  }
  async function save() {
    if (!detail || !current) return;
    const faq=detail.kind==='faq';
    const payload=faq?{generation:current.generation,title:form.title,items:faqItems,seo_title:form.seo_title,seo_description:form.seo_description}:{generation:current.generation,...form};
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/${faq?'faq-draft':'draft'}`, { method:'PUT', body:JSON.stringify({...payload,attachments:attached.map(item=>item.id)}) });
    await reload(); notice = true;
  }
  async function publish() {
    if (!detail || !current || current.draft_revision === null || dirty) return;
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/publish`, { method:'POST', body:JSON.stringify({generation:current.generation,draft_revision:current.draft_revision}) });
    await reload(); notice = true;
  }
  async function unpublish() {
    if (!detail || !current || current.published_revision === null || dirty || !unpublishPending) return;
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/unpublish`,{method:'POST',body:JSON.stringify({generation:current.generation,published_revision:current.published_revision})});
    await reload(); notice=true;
  }
  async function changeExposure(scope: Scope) {
    if (!detail) return;
    await boApi(`/apibo/contents/${detail.id}/exposure/${scope}`, {method:'PUT',body:JSON.stringify({generation:detail.exposure[scope].generation,visibility:exposureChoice[scope]})});
    await loadDetail(detail.id); notice = true;
  }
  onMount(() => { void run(async () => { await list(); await loadDefinitions(); languages = (await boApi<{data:Language[]}>('/apibo/contents/languages')).data; }); });
</script>

<svelte:head><title>{t('title')}</title></svelte:head>
<div class="page">
  <header><h1>{t('title')}</h1><p>{t('intro')}</p></header>
  {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
  {#if notice}<Alert kind="success">{t('saved')}</Alert>{/if}
  {#if !detail}
    <section class="panel">
      <div class="actions">
        <label>{t('kind')} <select bind:value={kind} disabled={busy}>{#each kinds as value}<option {value}>{t('kinds.'+value)}</option>{/each}</select></label>
        <Button disabled={busy} onclick={() => run(create)}>{t('create')}</Button>
        <Button variant="secondary" disabled={busy} onclick={() => run(async()=>{await list();await loadDefinitions();})}>{t('refresh')}</Button>
      </div>
      {#if rows.length === 0}<p>{t(busy ? 'loading' : 'none')}</p>{/if}
      {#each rows as row (row.id)}
        <div class="entry"><span>{t('kinds.'+row.kind)} · {contentTitle($uiLanguage,row)}</span><Button variant="secondary" disabled={busy} onclick={() => run(() => open(row.id))}>{t('open')}</Button></div>
      {/each}
      {#if cursor}<Button variant="secondary" disabled={busy} onclick={() => run(() => list(cursor))}>{t('more')}</Button>{/if}
    </section>
    {#if definitions.length}
      <section class="panel"><h2>{t('declared')}</h2><p>{t('declaredHint')}</p>
        {#each definitions as definition (definition.key)}
          <div class="entry"><span>{definitionLabel($uiLanguage,definition)} · {definition.key}</span>
            <Button variant="secondary" disabled={busy} onclick={()=>run(()=>definition.id?open(definition.id):provision(definition))}>{t(definition.id?'open':'provision')}</Button>
          </div>
        {/each}
      </section>
    {/if}
  {:else}
    <section class="panel">
      <div class="actions"><Button variant="secondary" disabled={busy || dirty} onclick={() => run(async () => { detail=null; current=null; saved=null; await list(); })}>{t('back')}</Button><strong>{t('kinds.'+detail.kind)} · {detail.content_key ?? detail.id}</strong></div>
      <div class="actions">
        {#each detail.locales as row (row.locale)}
          <Button variant={current?.locale === row.locale ? 'primary' : 'secondary'} disabled={busy || dirty} onclick={() => run(() => selectLocale(row))}>{row.locale} · {row.slug}</Button>
        {/each}
      </div>
      <div class="actions">
        <label>{t('locale')} <select bind:value={newLocale} disabled={busy || dirty}><option value="">{t('selectLocale')}</option>{#each languages.filter(lang => !detail?.locales.some(row => row.locale === lang.iso_code)) as lang (lang.iso_code)}<option value={lang.iso_code}>{lang.name}</option>{/each}</select></label>
        <label>{t('slug')} <input bind:value={slug} maxlength="160" disabled={busy || dirty}/></label>
        <Button disabled={busy || dirty || !newLocale || !slug} onclick={() => run(addLocale)}>{t('addLocale')}</Button>
      </div>
    </section>
    {#if current}
      <section class="panel">
        <div class="actions"><strong>{t('draft')}: {current.draft_revision ?? '–'} · {t('published')}: {current.published_revision ?? t('notPublished')}</strong><Button variant="secondary" disabled={busy} onclick={() => run(reload)}>{t('reload')}</Button></div>
        <label>{t('titleField')} <input bind:value={form.title} disabled={busy} maxlength="255"/></label>
        {#if detail.kind==='faq'}
          <p>{t('faqHint')}</p>
          {#if saved && saved.faq_items===null}<Alert kind="error">{t('faqLegacy')}</Alert>{/if}
          {#each faqItems as item,index}
            <div class="panel">
              <label>{t('faqQuestion')} <input bind:value={item.question} maxlength="500" disabled={busy}/></label>
              <label>{t('faqAnswer')} <textarea bind:value={item.answer} maxlength="8000" rows="4" disabled={busy}></textarea></label>
              <div class="actions">
                <Button variant="secondary" disabled={busy||index===0} onclick={()=>moveFaq(index,-1)}>{t('faqUp')}</Button>
                <Button variant="secondary" disabled={busy||index===faqItems.length-1} onclick={()=>moveFaq(index,1)}>{t('faqDown')}</Button>
                <Button variant="secondary" disabled={busy} onclick={()=>faqItems=faqItems.filter((_,i)=>i!==index)}>{t('faqRemove')}</Button>
              </div>
            </div>
          {/each}
          <Button variant="secondary" disabled={busy||faqItems.length>=100} onclick={()=>faqItems=[...faqItems,{question:'',answer:''}]}>{t('faqAdd')}</Button>
        {:else}
        <div class="actions">
          <Button variant={visualMode?'primary':'secondary'} disabled={busy} onclick={()=>visualMode=true}>{t('visual')}</Button>
          <Button variant={!visualMode?'primary':'secondary'} disabled={busy} onclick={()=>visualMode=false}>{t('source')}</Button>
        </div>
        {#if visualMode}
          <div class="actions">
            {#each formats as [tag, key]}
              <button type="button" disabled={busy} onmousedown={event=>event.preventDefault()} onclick={()=>editor?.format(tag)}>{t(key)}</button>
            {/each}
          </div>
          <small>{t('formatHint')}</small>
          <VisualEditor bind:this={editor} source={form.body} language={$uiLanguage??'en'} disabled={busy} label={t('body')} onChange={value=>form.body=value} onFocus={()=>{}}/>
        {:else}
          <label>{t('body')} <textarea bind:value={form.body} rows="12" maxlength="20000" disabled={busy}></textarea></label>
        {/if}
        <small>{t('bodyHint')}</small>
        {/if}
        <label>{t('seoTitle')} <input bind:value={form.seo_title} maxlength="255" disabled={busy}/></label>
        <label>{t('seoDescription')} <textarea bind:value={form.seo_description} rows="3" maxlength="4096" disabled={busy}></textarea></label>
        <h2>{t('attachments')}</h2>
        <p>{t('attachHint')}</p>
        <DocumentUploader language={$uiLanguage} maxBytes={maxDocumentBytes} accept={documentAccept} disabled={busy||attached.length>=50} onUpload={uploadDocument}/>
        <h3>{t('availableDocuments')}</h3>
        <DocumentSelector documents={available.filter(item=>!attached.some(doc=>doc.id===item.id))} language={$uiLanguage} disabled={busy||attached.length>=50} onSelect={attach}/>
        {#if documentCursor}<Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadDocuments(documentCursor))}>{t('moreDocuments')}</Button>{/if}
        <h3>{t('attachedDocuments')}</h3>
        {#if attached.length===0}<p>{t('noAttachments')}</p>{/if}
        {#each attached as item (item.id)}
          <div class="entry">
            <span>{item.originalName}</span>
            <div class="actions">
              <Button variant="secondary" disabled={busy} onclick={()=>preview(item)}>{t('viewDocument')}</Button>
              <Button variant="secondary" disabled={busy} onclick={()=>{attached=attached.filter(doc=>doc.id!==item.id);if(previewDocument?.id===item.id)previewDocument=null;}}>{t('detach')}</Button>
            </div>
          </div>
        {/each}
        {#if previewDocument}
          {#key previewDocument.id}
            <DocumentViewer document={previewDocument} language={$uiLanguage} maxPreviewBytes={maxDocumentBytes} loadPrivatePreview={loadPreview} onDownload={downloadDocument}/>
          {/key}
          <Button variant="secondary" onclick={()=>previewDocument=null}>{t('closeDocument')}</Button>
        {/if}
        {#if dirty}<p>{t('unsaved')}</p>{/if}
        <div class="actions"><Button disabled={busy || !form.title.trim() || !dirty || (detail.kind==='faq' && !faqValid)} onclick={() => run(save)}>{t('save')}</Button><Button disabled={busy || dirty || current.draft_revision === null} onclick={() => run(publish)}>{t('publish')}</Button></div>
        {#if current.published_revision !== null}
          {#if unpublishPending}
            <p>{t('unpublishHint')}</p>
            <div class="actions">
              <Button disabled={busy||dirty} onclick={()=>run(unpublish)}>{t('confirmUnpublish')}</Button>
              <Button variant="secondary" disabled={busy} onclick={()=>unpublishPending=false}>{t('cancel')}</Button>
            </div>
          {:else}
            <Button variant="secondary" disabled={busy||dirty} onclick={()=>unpublishPending=true}>{t('unpublish')}</Button>
          {/if}
        {/if}
        <h2>{t('preview')}</h2>
        {#if saved}
          <article class="preview"><h3>{saved.title}</h3><!-- Server-sanitized saved revision only. -->{@html saved.body}</article>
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
            {#if inspected.attachments.length}<h4>{t('attachments')}</h4><ul>{#each inspected.attachments as item (item.id)}<li>{item.originalName}</li>{/each}</ul>{/if}
          </article>
          {#if restorePending}
            <p>{t('restoreHint')}</p>
            <div class="actions"><Button disabled={busy||dirty} onclick={()=>run(restore)}>{t('confirmRestore')}</Button><Button variant="secondary" disabled={busy} onclick={()=>restorePending=false}>{t('cancel')}</Button></div>
          {:else}
            <Button disabled={busy||dirty} onclick={()=>restorePending=true}>{t('restore')}</Button>
          {/if}
        {/if}
      </section>
    {/if}
    <section class="panel">
      <h2>{t('exposure')}</h2>
      {#each scopes as scope}
        <div class="actions">
          <label>{t('scopes.'+scope)} <select bind:value={exposureChoice[scope]} disabled={busy || dirty}><option value="hidden">{t('hidden')}</option><option value="public" disabled={!detail.exposure[scope].eligible}>{t('public')}</option></select></label>
          {#if !detail.exposure[scope].eligible}<small>{t('ineligible')}</small>{/if}
          <Button disabled={busy || dirty || exposureChoice[scope] === detail.exposure[scope].visibility} onclick={() => run(() => changeExposure(scope))}>{t('apply')}</Button>
        </div>
      {/each}
    </section>
  {/if}
</div>

<style>
  .page { display:grid; gap:1rem; max-width:1100px; margin:auto; }
  .panel { display:grid; gap:1rem; padding:1.25rem; border:1px solid var(--bo-border); border-radius:14px; background:var(--bo-surface); }
  .actions,.entry { display:flex; flex-wrap:wrap; align-items:center; gap:0.75rem; }
  .entry { justify-content:space-between; border-top:1px solid var(--bo-border); padding-top:0.75rem; overflow-wrap:anywhere; }
  label { display:grid; gap:0.3rem; }
  input,select,textarea { padding:0.5rem; border:1px solid var(--bo-border); border-radius:6px; background:var(--bo-surface); color:var(--bo-text); min-width:0; }
  textarea { width:100%; box-sizing:border-box; }
  .preview { overflow-wrap:anywhere; border:1px solid var(--bo-border); padding:1rem; }
</style>
