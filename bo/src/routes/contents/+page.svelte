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
  import EditorialMediaList from '../../EditorialMediaList.svelte';
  import Button from '../../../../components/Button.svelte';
  import Alert from '../../../../components/Alert.svelte';
  import Modal from '../../../../components/Modal.svelte';
  import RichTextEditor from '../../../../components/RichTextEditor.svelte';
  import { kinds, scopes, label, definitionLabel, contentTitle, errorKey, editingLanguage, coverTypes, isCoverImage, reorderAttachments, revisionMedia, publicationStatus, mediaName, selectedImageMetadata, imageMetadataError, type Kind, type Scope, type Structure, type StructureEntry, type Definition, type Detail, type LocaleRow, type Revision, type OfficialVersion, type FaqItem, type Attachment, type EditorialContext, type DeletionPlan, type TrashPage } from '../../presentation';

  const menuComponents=import.meta.glob<Component<{contentId:string|null;disabled?:boolean}>>('../../../menus/ContentMenuSelector.svelte',{eager:true,import:'default'});
  // A Vite glob can be empty even though its inferred index signature is non-optional.
  const MenuSelector=Object.values(menuComponents).at(0);
  let menuReadable=$state(false);
  let moving=$state(false);
  let deletion=$state<DeletionPlan|null>(null);
  let deleteOpen=$state(false);
  let strategy=$state<'trash'|'move'|null>(null);
  let trash=$state<TrashPage>({generation:0,items:[],next:null});
  let trashMenu=$state<string|null>(null);
  let collection = $state<Structure>({generation:0,items:[],next:null});
  let rootTab = $state<Kind|'declared'|'trash'>('section');
  let detailTab = $state<'info'|'section'|'page'>('info');
  let editLocale = $state('');
  let context = $state<EditorialContext>({languages:[],multilingual:false,canEdit:false,canPublish:false});
  let contextReady = $state(false);
  let definitions = $state<Definition[]>([]);
  let detail = $state<Detail | null>(null);
  let current = $state<LocaleRow | null>(null);
  const newIdentity = $derived(detail!==null&&detail.id==='');
  const pendingLocale = $derived(current!==null&&current.slug==='');
  let saved = $state<Revision | null>(null);
  let mediaSource = $state<{locale:string;revision:number}|null>(null);
  let historyOpen = $state(false);
  let historyRows = $state<OfficialVersion[]>([]);
  let disableRevisionOpen = $state(false);
  const versioned = $derived(detail?.revision === true);
  const historyAvailable = $derived(versioned || current?.has_official_versions === true || current?.official_version != null);
  const publishTarget = $derived(current?.draft_revision ?? (versioned && current?.official_version == null ? current?.published_revision ?? null : null));
  let inspected = $state<Revision | null>(null);
  let restorePending = $state(false);
  let unpublishPending = $state(false);
  let faqItems = $state<FaqItem[]>([]);
  let attached = $state<Attachment[]>([]);
  let coverId = $state<string|null>(null);
  let cover = $state<Attachment|null>(null);
  const supportsCover = $derived(detail?.kind==='section'||detail?.kind==='page'||detail?.kind==='faq');
  const gallery = $derived(attached.filter(item=>isCoverImage(item)&&item.id!==coverId));
  let available = $state<Attachment[]>([]);
  const coverChoices = $derived([...gallery,...available.filter(item=>isCoverImage(item)&&item.id!==coverId&&!attached.some(doc=>doc.id===item.id))]);
  const attachedDocuments = $derived(attached.filter(item=>!isCoverImage(item)));
  const availableDocuments = $derived(available.filter(item=>!isCoverImage(item)&&!attached.some(doc=>doc.id===item.id)));
  const availableImages = $derived(available.filter(item=>isCoverImage(item)&&item.id!==coverId&&!attached.some(doc=>doc.id===item.id)));
  let documentCursor = $state<string|null>(null);
  let previewDocument = $state<Attachment|null>(null);
  let metadataItem = $state<Attachment|null>(null);
  let purgeItem = $state<Attachment|null>(null);
  function closePurge(){if(!busy)purgeItem=null;}
  function requestPurge(item:Attachment){
    if(busy||!context.canEdit||pendingLocale||!availableImages.some(row=>row.id===item.id&&row.canPurge===true))return;
    purgeItem=item;
  }
  async function purgeImage(){
    if(!purgeItem||!detail||!current||!context.canEdit||pendingLocale)return;
    const item=purgeItem;
    if(!availableImages.some(row=>row.id===item.id&&row.canPurge===true))return;
    // Do not reload the content form: preserve unsaved editorial changes.
    await boApi(documentPath(detail.id,current.locale)+'/'+item.id,{method:'DELETE'});
    available=available.filter(row=>row.id!==item.id);
    if(previewDocument?.id===item.id)previewDocument=null;
    purgeItem=null;
  }
  let metadataName = $state('');
  let metadataAlt = $state('');
  let metadataError = $state('');
  const imageMetadata = $derived(selectedImageMetadata([cover,...attached]));
  const savedImageMetadata = $derived(saved?selectedImageMetadata([revisionMedia(saved).cover,...revisionMedia(saved).attachments]):[]);
  function editImage(item:Attachment) {
    if(busy||pendingLocale||!context.canEdit||!isCoverImage(item))return;
    if(item.id!==coverId&&!attached.some(row=>row.id===item.id))return;
    metadataItem=item;metadataName=mediaName(item);metadataAlt=item.alt??'';metadataError='';
  }
  function closeImageMetadata(){metadataItem=null;metadataName='';metadataAlt='';metadataError='';}
  function applyImageMetadata() {
    if(!metadataItem||busy||pendingLocale||!context.canEdit)return;
    const item=metadataItem;
    if(item.id!==coverId&&!attached.some(row=>row.id===item.id)){closeImageMetadata();return;}
    const issue=imageMetadataError(item,metadataName,metadataAlt,[cover,...attached]);
    if(issue){metadataError=issue;return;}
    const next={...item,displayName:metadataName.trim(),alt:metadataAlt.trim()};
    if(cover?.id===item.id)cover=next;
    attached=attached.map(row=>row.id===item.id?next:row);
    closeImageMetadata();
  }
  const maxDocumentBytes = 10*1024*1024;
  const coverAccept = coverTypes.join(',');
  const documentAccept = 'application/pdf,text/plain';
  const faqValid = $derived(faqItems.length > 0 && faqItems.every(item => item.question.trim() && item.answer.trim()));
  let form = $state({ title: '', body: '', seo_title: '', seo_description: '' });
  let followSeoTitle=$state(true);
  let slugPreview=$state('');
  let slugPreviewFailed=$state(false);
  function changeTitle(value:string) {
    form.title=value;
    if(followSeoTitle)form.seo_title=value;
  }
  function changeSeoTitle(value:string) {
    form.seo_title=value;
    followSeoTitle=value===form.title;
  }
  // The actual saved slug always comes from the server. Preview is advisory.
  $effect(()=>{
    const title=form.title,locale=editLocale,preview=pendingLocale&&context.canEdit;
    slugPreview='';slugPreviewFailed=false;
    if(!preview||!locale||!title.trim())return;
    const controller=new AbortController();
    const timer=setTimeout(()=>{
      const query=new URLSearchParams({locale,title});
      void boApi<{data:{slug:string}}>('/apibo/contents/slug-preview?'+query,{signal:controller.signal})
        .then(result=>{if(!controller.signal.aborted)slugPreview=result.data.slug;})
        .catch(()=>{if(!controller.signal.aborted)slugPreviewFailed=true;});
    },180);
    return ()=>{clearTimeout(timer);controller.abort();};
  });
  let exposureChoice = $state<Record<Scope, 'hidden' | 'public'>>({app:'hidden',front:'hidden'});
  let busy = $state(false);
  let error = $state('');
  let notice = $state(false);
  const t = $derived((key: string) => label($uiLanguage, key));
  const dirty = $derived(context.canEdit && current !== null && (form.title !== (saved?.title ?? '') || form.body !== (saved?.body ?? '') || form.seo_title !== (saved?.seo_title ?? '') || form.seo_description !== (saved?.seo_description ?? '') || (detail?.kind === 'faq' && JSON.stringify(faqItems) !== JSON.stringify(saved?.faq_items ?? [])) || (!pendingLocale && (JSON.stringify(imageMetadata)!==JSON.stringify(savedImageMetadata) || coverId !== (saved?revisionMedia(saved).coverId:null) || JSON.stringify(attached.map(item=>item.id)) !== JSON.stringify((saved?revisionMedia(saved).attachments:[]).map(item=>item.id))))));
  const canChangeRevision = $derived(!moving && context.canEdit && context.canPublish && (newIdentity || (!dirty && typeof detail?.revision_generation === 'number')));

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
  async function root(value:Kind|'declared'|'trash'=rootTab) {
    rootTab=value;
    moving=false;historyOpen=false;disableRevisionOpen=false;
    detail=null;current=null;saved=null;detailTab='info';
    if(value==='declared')await loadDefinitions();else if(value==='trash')await loadTrash();else await list(value,null);
  }
  async function loadTrash(after:string|null=null) {
    const result=(await boApi<{data:TrashPage}>('/apibo/contents/trash'+(after?'?after='+encodeURIComponent(after):''))).data;
    if(after&&result.generation!==trash.generation){trash=result;await loadTrash();error='errors.conflict';return;}
    trash=after?{...result,items:[...trash.items,...result.items]}:result;
  }
  async function restoreDeleted(id:string) {
    if(!context.canEdit||!window.confirm(t('restoreTrashConfirm')))return;
    await boApi('/apibo/contents/'+id+'/restore-trash',{method:'POST',body:JSON.stringify({generation:trash.generation})});
    await loadTrash();notice=true;
  }
  async function beginDelete() {
    if(!detail||newIdentity||dirty||!context.canEdit||!context.canPublish||detail.content_key)return;
    deletion=null;strategy=null;deleteOpen=true;
    deletion=(await boApi<{data:DeletionPlan}>('/apibo/contents/'+detail.id+'/deletion')).data;
    if(deletion.sections===0&&deletion.articles===0)strategy='trash';
  }
  function closeDelete(){deleteOpen=false;deletion=null;strategy=null;}
  async function deleteContent(target:string|null,generation:number) {
    if(!detail||!deletion||!strategy||dirty||!context.canEdit||!context.canPublish||detail.content_key)return;
    const id=detail.id;
    await boApi('/apibo/contents/'+id,{method:'DELETE',body:JSON.stringify({strategy,target,generation})});
    closeDelete();await back();notice=true;
  }
  async function showTab(value:'info'|'section'|'page') {
    if(!detail||dirty||newIdentity)return;
    detailTab=value;moving=false;
    if(value!=='info'){await loadDetail(detail.id);await list(value,detail.id);}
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
    if(!context.multilingual||dirty||newIdentity||!context.languages.some(row=>row.iso_code===value))return;
    editLocale=value;setTranslationLanguage(value);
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
    current = null; saved = null; mediaSource=null; historyOpen=false; historyRows = []; disableRevisionOpen=false; inspected = null; restorePending = false; unpublishPending = false; faqItems = []; attached=[]; coverId=null; cover=null; available=[]; documentCursor=null; previewDocument=null; purgeItem=null; closeImageMetadata();
    form = { title:'', body:'', seo_title:'', seo_description:'' };
    followSeoTitle=true;
    if(!row){

      if(detail&&editLocale&&context.canEdit){
        if(detail.id){
          const primary=context.languages.find(language=>language.primary)?.iso_code;
          const candidates=detail.locales.filter(item=>item.locale!==editLocale&&(item.draft_revision??item.published_revision)!==null);
          const source=candidates.find(item=>item.locale===primary)??candidates[0];
          const revision=source?.draft_revision??source?.published_revision;
          if(source&&revision!=null){
            const inherited=(await boApi<{data:Revision}>(`/apibo/contents/${detail.id}/${source.locale}/revisions/${revision}`)).data;
            const media=revisionMedia(inherited);
            mediaSource={locale:source.locale,revision};
            coverId=media.coverId;
            cover=media.cover?{...media.cover,...(media.cover.alt!==undefined?{alt:''}:{})}:null;
            attached=media.attachments.map(item=>({...item,...(item.alt!==undefined?{alt:''}:{})}));
          }
        }
        current={locale:editLocale,slug:'',generation:0,draft_revision:null,published_revision:null};
      }
      return;
    }
    const revision = row.draft_revision ?? row.published_revision;
    if (revision !== null && detail) {
      saved = (await boApi<{data: Revision}>(`/apibo/contents/${detail.id}/${row.locale}/revisions/${revision}`)).data;
      form = { title:saved.title, body:saved.body, seo_title:saved.seo_title, seo_description:saved.seo_description };
      followSeoTitle=!saved.seo_title||saved.seo_title===saved.title;
      faqItems = (saved.faq_items ?? []).map(item=>({...item}));
      const media=revisionMedia(saved);
      coverId=media.coverId;
      cover=media.cover;
      attached=media.attachments.map(item=>({...item}));
    }
    current = row;
    await loadDocuments();
  }
  async function open(id: string) {
    current = null; saved = null; detail = null;
    form = { title:'', body:'', seo_title:'', seo_description:'' };
    detailTab='info';moving=false;
    const loaded = await loadDetail(id);
    await selectLocale(loaded.locales.find(row=>row.locale===editLocale)??null);
  }
  async function reload() {
    if (!detail||newIdentity||pendingLocale) return;
    current = null;
    const loaded = await loadDetail(detail.id);
    await selectLocale(loaded.locales.find(item=>item.locale===editLocale)??null);
  }
  function documentPath(id:string,locale:string) {
    return `/apibo/contents/${id}/${locale}/documents`;
  }
  async function loadDocuments(after:string|null=null) {
    if(!detail||!current||pendingLocale)return;
    const result=(await boApi<{data:Attachment[]}>(documentPath(detail.id,current.locale)+(after?'?after='+encodeURIComponent(after):''))).data;
    available=after?[...available,...result]:result;
    if(coverId&&!cover){
      const match=available.find(item=>item.id===coverId&&isCoverImage(item));
      if(match)cover=match;
    }
    documentCursor=result.length===100?result[99].id:null;
  }
  function attach(item:DocumentItem) {
    const candidate=available.find(doc=>doc.id===item.id);
    if(context.canEdit && candidate && candidate.id!==coverId && attached.length<50 && !attached.some(doc=>doc.id===candidate.id))attached=[...attached,candidate];
  }
  type ImageRole='gallery'|'cover';
  type Warning={status:'confirmation_required';usage:ImageRole;uploadId:string;confirmationId:string;width:number;height:number;insufficient:string[]};
  type Ready={status:'ready';usage:ImageRole;document:Attachment};
  let warning=$state.raw<{data:Warning;name:string;resolve:(accept:boolean)=>void}|null>(null);
  function answerImage(accept:boolean) {
    const pending=warning;
    warning=null;
    pending?.resolve(accept);
  }
  async function prepareImage(source:File|Attachment,role:ImageRole):Promise<Attachment|null> {
    if(!detail||!current||pendingLocale||!context.canEdit||!context.managedImages)return null;
    const owner=detail.id,locale=current.locale;
    const base=`/apibo/contents/${owner}/${locale}/images`;
    const form=new FormData();
    if(source instanceof File)form.append('file',source);
    let response=(await boApi<{data:Warning|Ready}>(source instanceof File?`${base}/${role}`:`${base}/${source.id}/${role}`,{
      method:'POST',...(source instanceof File?{body:form}:{}),skipLocales:true
    })).data;
    let expected=source instanceof File?null:source.id;
    if(response.status==='confirmation_required'){
      const data=response;
      if(data.usage!==role||(expected&&data.uploadId!==expected)||![data.uploadId,data.confirmationId].every(id=>/^[a-f0-9]{32}$/.test(id)))throw new Error();
      expected=data.uploadId;
      const path=`${base}/${data.uploadId}/${role}/${data.confirmationId}`;
      const accepted=await new Promise<boolean>(resolve=>{
        warning={data,name:source instanceof File?source.name:mediaName(source),resolve};
      });
      if(!accepted){
        await boApi(path,{method:'DELETE',skipLocales:true});
        return null;
      }
      response=(await boApi<{data:Ready}>(path+'/confirm',{method:'POST',body:JSON.stringify({confirmed:true}),skipLocales:true})).data;
    }
    if(response.status!=='ready'||response.usage!==role||(expected&&response.document.id!==expected)||!isCoverImage(response.document))throw new Error();
    if(detail?.id!==owner||current?.locale!==locale)return null;
    return response.document;
  }
  function importImage(input:HTMLInputElement) {
    const file=input.files?.[0];
    input.value='';
    if(!file||attached.length>=50)return;
    void run(async()=>{
      const result=await prepareImage(file,'gallery');
      if(!result)return;
      available=[result,...available.filter(row=>row.id!==result.id)];
      attach(result);
      await loadDocuments();
    });
  }
  function addImage(item:DocumentItem) {
    if(!context.managedImages){attach(item);return;}
    const source=availableImages.find(row=>row.id===item.id);
    if(source&&attached.length<50)void run(async()=>{
      if(await prepareImage(source,'gallery'))attach(source);
    });
  }
  function chooseCover(item:Attachment) {
    const candidate=attached.find(doc=>doc.id===item.id)??available.find(doc=>doc.id===item.id);
    if(busy||pendingLocale||!context.canEdit||!supportsCover||!candidate||candidate.id===coverId||!isCoverImage(candidate))return;
    const former=cover;
    if(!context.managedImages){applyCover(candidate,former);return;}
    void run(async()=>{
      if(!await prepareImage(candidate,'cover'))return;
      if(former&&attached.some(row=>row.id===candidate.id)&&!await prepareImage(former,'gallery'))return;
      applyCover(candidate,former);
    });
  }
  function applyCover(candidate:Attachment,former:Attachment|null) {
    if(former&&!available.some(doc=>doc.id===former.id))available=[former,...available];
    if(previewDocument?.id===coverId)previewDocument=null;
    // Gallery selection swaps the former cover into the selected position; inventory selection releases it to inventory.
    attached=attached.flatMap(doc=>doc.id===candidate.id
      ? (former&&!attached.some(other=>other.id===former.id)?[former]:[])
      : [doc]);
    cover=candidate;coverId=candidate.id;
  }
  function removeCover() {
    if(busy||pendingLocale||!context.canEdit||!supportsCover)return;
    if(previewDocument?.id===coverId)previewDocument=null;
    // Removing the cover releases it to the existing inventory, not the gallery.
    if(cover&&!available.some(item=>item.id===cover?.id))available=[cover,...available];
    cover=null;coverId=null;
  }
  async function uploadDocument(file:File) {
    if(context.managedImages&&!documentAccept.split(',').includes(file.type)){
      error='documentTypeHint';
      throw new Error(t(error));
    }
    if(busy||!context.canEdit||!detail||!current||pendingLocale||attached.length>=50)throw new Error(errorKey(null));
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
  function detach(item:Attachment) {
    if(!context.canEdit||busy)return;
    attached=attached.filter(doc=>doc.id!==item.id);
    if(previewDocument?.id===item.id)previewDocument=null;
  }
  function reorderMedia(source:string,target:string,after:boolean) {
    if(!context.canEdit||busy||pendingLocale)return;
    attached=reorderAttachments(attached,source,target,after);
  }
  function preview(item:DocumentItem) {
    const owned=[cover,...attached,...available,inspected?.cover,...(inspected?.attachments??[])].find(row=>row?.id===item.id);
    if(owned)previewDocument=owned;
  }
  async function loadPreview(item:DocumentItem,signal:AbortSignal) {
    if(!detail||!current)throw new Error('Unavailable');
    return boApiBlob(documentPath(detail.id,mediaSource?.locale??current.locale)+'/'+item.id+'/preview',{maxBytes:maxDocumentBytes,mimeType:item.mimeType},{signal,skipLocales:true});
  }
  async function downloadDocument(item:DocumentItem) {
    if(!detail||!current)throw new Error('Unavailable');
    const owner=detail.id,locale=current.locale;
    const blob=await boApiBlob(documentPath(owner,mediaSource?.locale??locale)+'/'+item.id+'/download',{maxBytes:maxDocumentBytes,mimeType:'application/octet-stream'},{skipLocales:true});
    if(detail?.id!==owner||current?.locale!==locale||blob.size!==item.size)throw new Error('Unavailable');
    const url=URL.createObjectURL(blob);
    const link=document.createElement('a');
    link.href=url;link.download=item.originalName;
    document.body.append(link);
    try{link.click();}finally{link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);}
  }
  async function changeRevisionMode(enabled:boolean,confirmDisable=false) {
    if(!detail||!canChangeRevision||typeof detail.revision_generation!=='number'||enabled===versioned)return;
    const result=await boApi<{data:{revision:boolean;revision_generation:number}}>(`/apibo/contents/${detail.id}/revision-mode`,{method:'PUT',body:JSON.stringify({revision:enabled,revision_generation:detail.revision_generation,...(!enabled?{confirm_disable:confirmDisable}:{})})});
    detail={...detail,...result.data};
    disableRevisionOpen=false;
    closeHistory();
    notice=true;
  }
  function toggleRevision(event:Event) {
    const checkbox=event.currentTarget as HTMLInputElement;
    const enabled=checkbox.checked;
    if(!canChangeRevision||busy||enabled===versioned){checkbox.checked=versioned;return;}
    if(newIdentity&&detail){detail={...detail,revision:enabled};return;}
    checkbox.checked=versioned;
    if(!enabled){disableRevisionOpen=true;return;}
    void run(()=>changeRevisionMode(true));
  }
  async function openHistory() {
    if(!current||pendingLocale||newIdentity||!historyAvailable)return;
    historyOpen=true;inspected=null;restorePending=false;historyRows=[];
    await loadHistory();
  }
  function closeHistory(){historyOpen=false;inspected=null;restorePending=false;}
  async function loadHistory(before: number | null = null) {
    if (!detail || !current || pendingLocale || !historyAvailable) return;
    const result = await boApi<{data:OfficialVersion[]}>(`/apibo/contents/${detail.id}/${current.locale}/official-versions` + (before === null ? '' : '?before=' + before));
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
    const primary=context.languages.find(row=>row.primary)?.iso_code;
    if(!primary){error='noPrimary';return;}
    const ancestors:StructureEntry[]=parent&&detail?.id===parent?[...detail.breadcrumbs,{
      id:detail.id,kind:detail.kind,content_key:detail.content_key,parent_id:detail.parent_id,
      sort_order:0,titles:form.title?{[editLocale]:form.title}:{}
    }]:[];
    editLocale=primary;setTranslationLanguage(primary);
    detail={id:'',kind,content_key:null,parent_id:parent,breadcrumbs:ancestors,structure_generation:0,revision:false,locales:[],
      exposure:{app:{visibility:'hidden',generation:0,eligible:true},front:{visibility:'hidden',generation:0,eligible:true}}};
    exposureChoice={app:'hidden',front:'hidden'};
    detailTab='info';moving=false;
    await selectLocale(null);
  }
  async function discardPending() {
    if(!pendingLocale)return;
    if((dirty||(newIdentity&&versioned))&&!window.confirm(t('discardPending')))return;
    if(newIdentity){await back();return;}
    const existing=detail?.locales.find(row=>row.locale===context.languages.find(language=>language.primary)?.iso_code)??detail?.locales[0];
    if(existing){editLocale=existing.locale;setTranslationLanguage(editLocale);await selectLocale(existing);}
    else await back();
  }
  function moveFaq(index:number,direction:-1|1) {
    const next=index+direction;
    if(!context.canEdit||next<0||next>=faqItems.length)return;
    const copy=[...faqItems];
    [copy[index],copy[next]]=[copy[next],copy[index]];
    faqItems=copy;
  }
  async function save(directPublish=false) {
    if (!detail || !current || !context.canEdit) return;
    const faq=detail.kind==='faq';
    if(pendingLocale){
      const endpoint=directPublish?'initial-publish':'initial-draft';
      const initial={...form,...(faq?{items:faqItems}:{})};
      if(newIdentity){
        const result=(await boApi<{data:{id:string;locale:string}}>('/apibo/contents/'+endpoint,{method:'POST',
          body:JSON.stringify({...initial,kind:detail.kind,parent_id:detail.parent_id,locale:editLocale,...(versioned?{revision:true}:{})})})).data;
        editLocale=result.locale;setTranslationLanguage(editLocale);
        await open(result.id);
      }else{
        await boApi('/apibo/contents/'+detail.id+'/'+current.locale+'/'+endpoint,{method:'POST',body:JSON.stringify({...initial,...(mediaSource?{media_source:mediaSource}:{})})});
        await open(detail.id);
      }
      notice=true;return;
    }
    const payload=faq?{generation:current.generation,title:form.title,items:faqItems,seo_title:form.seo_title,seo_description:form.seo_description}:{generation:current.generation,...form};
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/${directPublish?(faq?'publish-faq-draft':'publish-draft'):(faq?'faq-draft':'draft')}`, { method:'PUT', body:JSON.stringify({...payload,attachments:attached.map(item=>item.id),...(supportsCover?{cover_id:coverId}:{}),...(imageMetadata.length||savedImageMetadata.length?{image_metadata:imageMetadata}:{})}) });
    await reload(); notice = true;
  }
  async function publish() {
    if (!detail || !current || !context.canPublish) return;
    if (dirty || pendingLocale) {
      if (!context.canEdit || !form.title.trim() || (detail.kind==='faq' && !faqValid)) return;
      await save(true); return;
    }
    if (publishTarget === null) return;
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/publish`, { method:'POST', body:JSON.stringify({generation:current.generation,draft_revision:publishTarget}) });
    await reload(); notice = true;
  }
  async function unpublish() {
    if (!detail || !current || !context.canPublish || current.published_revision === null || dirty || !unpublishPending) return;
    await boApi(`/apibo/contents/${detail.id}/${current.locale}/unpublish`,{method:'POST',body:JSON.stringify({generation:current.generation,published_revision:current.published_revision})});
    await reload(); notice=true;
  }
  async function changeExposure(scope: Scope) {
    if (!detail||newIdentity||!context.canPublish) return;
    await boApi(`/apibo/contents/${detail.id}/exposure/${scope}`, {method:'PUT',body:JSON.stringify({generation:detail.exposure[scope].generation,visibility:exposureChoice[scope]})});
    await loadDetail(detail.id); notice = true;
  }
  onMount(() => { void run(initialize); });
</script>

<svelte:head><title>{t('title')}</title></svelte:head>
<div class="page bo-stack bo-u-gap-5">
  {#if !detail}<header class="page-heading"><h1>{t('title')}</h1><p>{t('intro')}</p></header>{/if}
  {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
  {#if notice}<Alert kind="success">{t('saved')}</Alert>{/if}
  {#if !contextReady}
    <p>{t(busy?'loading':'errors.unavailable')}</p>
    <Button variant="secondary" disabled={busy} onclick={()=>run(initialize)}>{t('refresh')}</Button>
  {:else}
    {#if context.multilingual}
      <AdminLanguageBar value={editLocale} languages={context.languages} onChange={value=>run(()=>chooseLanguage(value))} disabled={busy||dirty||moving||newIdentity}/>
    {/if}
    {#if !detail}
      <nav class="actions tabs bo-cluster" aria-label={t('title')}>
        {#each [...kinds,'declared','trash'] as value}
          <Button variant={rootTab===value?'primary':'secondary'} aria-pressed={rootTab===value} disabled={busy} onclick={()=>run(()=>root(value as Kind|'declared'|'trash'))}>{t('collections.'+value)}</Button>
        {/each}
      </nav>
      {#if rootTab==='trash'}
        <section class="panel bo-panel">
          <h2>{t('collections.trash')}</h2><p>{t('trashHint')}</p>
          <Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadTrash())}>{t('refresh')}</Button>
          {#each trash.items as row (row.id)}
            <div class="entry bo-cluster bo-u-between"><span>{contentTitle(editLocale,row,$uiLanguage)} · {row.deleted_at}</span>
              <div class="actions bo-cluster">
                {#if row.id===row.batch_id}<Button variant="secondary" disabled={busy||!context.canEdit} onclick={()=>run(()=>restoreDeleted(row.id))}>{t('restoreTrash')}</Button>{/if}
                {#if MenuSelector&&menuReadable}<Button variant="secondary" disabled={busy} onclick={()=>trashMenu=row.id}>{t('trashMenus')}</Button>{/if}
              </div>
            </div>
          {/each}
          {#if !trash.items.length}<p>{t('none')}</p>{/if}
          {#if trash.next}<Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadTrash(trash.next))}>{t('more')}</Button>{/if}
        </section>
        {#if MenuSelector&&trashMenu}<Modal open={true} title={t('trashMenus')} onClose={()=>trashMenu=null}>
          <MenuSelector contentId={trashMenu} disabled={!context.canEdit}/>
        </Modal>{/if}
      {:else if rootTab==='declared'}
        <section class="panel bo-panel"><h2>{t('declared')}</h2><p>{t('declaredHint')}</p>
          {#each definitions as definition (definition.key)}
            <div class="entry bo-cluster bo-u-between"><span>{definitionLabel($uiLanguage,definition)}</span>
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
      <header class="detail-heading">
        <nav class="actions breadcrumbs bo-cluster" aria-label={t('breadcrumb')}>
          <Button variant="secondary" disabled={busy||dirty||moving} onclick={()=>run(()=>root(detail?.content_key?'declared':detail?.kind==='section'||detail?.parent_id?'section':detail?.kind??rootTab))}>{t('title')}</Button>
          {#each detail.breadcrumbs as ancestor (ancestor.id)}
            <span aria-hidden="true">/</span><Button variant="secondary" disabled={busy||dirty||moving} onclick={()=>run(()=>open(ancestor.id))}>{contentTitle(editLocale,ancestor,$uiLanguage)}</Button>
          {/each}
          <span aria-hidden="true">/</span><strong>{form.title||detail.content_key||t('kinds.'+detail.kind)}</strong>
        </nav>
        <div class="actions form-heading bo-cluster">
          {#if pendingLocale}
            <Button variant="secondary" disabled={busy||moving} onclick={()=>run(discardPending)}>{t('cancel')}</Button>
          {:else}
            <Button variant="secondary" disabled={busy||dirty||moving} onclick={()=>run(back)}>{t('back')}</Button>
          {/if}
          <h1>{t((newIdentity?'createKind.':'kinds.')+detail.kind)}{#if form.title} : {form.title}{/if}</h1>
          {#if !newIdentity&&!detail.content_key&&context.canEdit&&context.canPublish}
            <Button variant="danger" disabled={busy||dirty||moving} onclick={()=>run(beginDelete)}>{t('deleteContent')}</Button>
          {/if}
          {#if current&&!pendingLocale&&detailTab==='info'&&historyAvailable}
            <Button class="history-button" variant="secondary" aria-label={t('history')} title={t('history')} disabled={busy||moving} onclick={()=>run(openHistory)}>
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M3 12a9 9 0 1 1 3 6.7M3 12V6m0 6h6M12 7v5l3 2"/>
              </svg>
            </Button>
          {/if}
        </div>
        {#if detail.kind==='section'&&!detail.content_key&&!newIdentity}
          <nav class="actions tabs bo-cluster" aria-label={t('sectionTabs')}>
            {#each (['info','section','page'] as const) as value}
              <Button variant={detailTab===value?'primary':'secondary'} aria-pressed={detailTab===value} disabled={busy||dirty||moving} onclick={()=>run(()=>showTab(value as 'info'|'section'|'page'))}>{t('sectionTab.'+value)}{#if value!=='info'} <span class="child-count">{detail.child_counts?.[value]??0}</span>{/if}</Button>
            {/each}
          </nav>
        {/if}
      </header>
      <Modal open={deleteOpen} title={t('deleteContent')} onClose={closeDelete}>
        <div class="history-panel">
          {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
          {#if deletion}
            <p><strong>{form.title||contentTitle(editLocale,detail,$uiLanguage)}</strong></p>
            <p>{t('deleteCounts')}</p><p>{t('sectionTab.section')}: {deletion.sections} · {t('sectionTab.page')}: {deletion.articles}</p>
            {#if deletion.sections||deletion.articles}
              <label class="strategy"><input type="radio" name="delete-strategy" value="trash" bind:group={strategy} disabled={busy}/>{t('deleteBranch')}</label>
              <label class="strategy"><input type="radio" name="delete-strategy" value="move" bind:group={strategy} disabled={busy}/>{t('moveChildren')}</label>
            {/if}
            {#if strategy==='trash'}
              <p>{t('trashWarning')}</p>
              <div class="actions bo-cluster"><Button variant="danger" disabled={busy} onclick={()=>run(()=>deleteContent(null,deletion!.generation))}>{t('confirmDelete')}</Button><Button variant="secondary" disabled={busy} onclick={closeDelete}>{t('cancel')}</Button></div>
            {:else if strategy==='move'}
              <EditorialDestination source={detail.id} sourceParent={detail.parent_id} generation={deletion.generation} language={$uiLanguage} locale={editLocale} {busy} deleting={true}
                onMove={(target,generation)=>run(()=>deleteContent(target,generation))} onCancel={()=>strategy=null}/>
            {/if}
          {:else if busy}<p role="status">{t('loading')}</p>{/if}
        </div>
      </Modal>
      {#if detailTab!=='info'}
        <EditorialCollection {collection} kind={detailTab} parent={detail.id} language={$uiLanguage} locale={editLocale} {busy} canEdit={context.canEdit}
          onOpen={id=>run(()=>open(id))} onCreate={()=>run(()=>create(detailTab as Kind,detail!.id))}
          onRefresh={()=>run(()=>list(detailTab as Kind,detail!.id))} onMore={()=>run(()=>list(detailTab as Kind,detail!.id,collection.next))}
          onMove={(id,before,generation)=>run(()=>move(id,detailTab as Kind,detail!.id,before,generation))}/>
      {:else}
        {#if !current}
          <section class="panel bo-panel"><h2>{t('sectionTab.info')}</h2><p>{t(editLocale?'missingTranslation':'noPrimary')}</p></section>
        {/if}
    <div class="form-grid">
      <aside class="form-sidebar">
        {#if supportsCover}
          <section class="panel cover-field bo-panel" aria-label={t('cover')}>
            <h2>{t('cover')}</h2>
            <p>{t('coverHint')}</p>
            {#if !current||pendingLocale}<small>{t('saveBeforeMedia')}</small>{/if}
            {#if cover&&current}
              <div class="cover-preview">
                {#key detail.id+'/'+current.locale+'/'+cover.id}
                  <DocumentViewer document={cover} language={$uiLanguage} maxPreviewBytes={maxDocumentBytes} loadPrivatePreview={loadPreview} onPreview={preview}/>
                {/key}
              </div>
              {#if cover.displayName!==undefined}<strong>{mediaName(cover)}</strong>{/if}
              {#if cover.alt}<small>{cover.alt}</small>{/if}
              <Button variant="secondary" disabled={busy} onclick={()=>preview(cover!)}>{t('viewCover')}</Button>
              <Button variant="secondary" disabled={busy||!context.canEdit||pendingLocale} onclick={()=>editImage(cover!)}>{t('editImageMetadata')}</Button>
            {:else if coverId}<Alert kind="error">{t('coverUnavailable')}</Alert>
            {:else}<p>{t('noCover')}</p>{/if}
            {#if coverId}<Button variant="secondary" disabled={busy||!context.canEdit||pendingLocale} onclick={removeCover}>{t('removeCover')}</Button>{/if}
            {#if current&&!pendingLocale&&coverChoices.length}
              <label>{t('chooseCover')}
                <select value="" disabled={busy||!context.canEdit} onchange={event=>{
                  const item=coverChoices.find(row=>row.id===event.currentTarget.value);
                  if(item)chooseCover(item);
                  event.currentTarget.value='';
                }}>
                  <option value="">{t('chooseCover')}</option>
                  {#each coverChoices as item (item.id)}<option value={item.id}>{mediaName(item)}</option>{/each}
                </select>
              </label>
            {:else if current&&!coverId&&!pendingLocale}<small>{t('chooseCoverFromGallery')}</small>{/if}
          </section>
        {/if}
          <section class="panel bo-panel" aria-label={t('revisionMode')}>
            <label class="strategy"><input type="checkbox" checked={versioned} disabled={busy||!canChangeRevision} onchange={toggleRevision}/> {t('revisionMode')}</label>
            <small>{t('revisionModeHint')}</small>
          </section>
        {#if !newIdentity}
          <Modal open={disableRevisionOpen} title={t('disableRevisionTitle')} onClose={()=>{if(!busy)disableRevisionOpen=false;}}>
            <p>{t('disableRevisionHint')}</p>
            {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
            <div class="actions bo-cluster">
              <Button variant="danger" disabled={busy||!canChangeRevision} onclick={()=>run(()=>changeRevisionMode(false,true))}>{t('confirmDisableRevision')}</Button>
              <Button variant="secondary" disabled={busy} onclick={()=>disableRevisionOpen=false}>{t('cancel')}</Button>
            </div>
          </Modal>
        {/if}
        {#if !detail.content_key&&(detail.kind==='page'||detail.kind==='section')&&!newIdentity}
          <section class="panel bo-panel" aria-label={t('location')}>
            <h2>{t('location')}</h2>
            <p>{detail.breadcrumbs.length?detail.breadcrumbs.map(row=>contentTitle(editLocale,row,$uiLanguage)).join(' / '):t('rootLocation')}</p>
            <Button variant="secondary" disabled={busy||dirty||moving||!context.canEdit} onclick={()=>moving=true}>{t('changeParent')}</Button>
          </section>
          <Modal open={moving} title={t('changeParent')} onClose={()=>{if(!busy)moving=false;}}>
            {#if moving}
              <EditorialDestination source={detail.id} sourceParent={detail.parent_id} generation={detail.structure_generation}
                language={$uiLanguage} locale={editLocale} {busy}
                onMove={(parent,generation)=>run(()=>relocate(parent,generation))} onCancel={()=>moving=false}/>
            {/if}
          </Modal>
        {/if}
    <section class="panel bo-panel">
      <h2>{t('exposure')}</h2>
      {#if newIdentity}<small>{t('saveBeforeMedia')}</small>{/if}
      {#each scopes as scope}
        <div class="actions exposure-row bo-cluster">
          <label>{t('scopes.'+scope)} <select bind:value={exposureChoice[scope]} disabled={busy || newIdentity || !context.canPublish || dirty}><option value="hidden">{t('hidden')}</option><option value="public" disabled={!detail.exposure[scope].eligible}>{t('public')}</option></select></label>
          {#if !detail.exposure[scope].eligible}<small>{t('ineligible')}</small>{/if}
          <Button disabled={busy || newIdentity || !context.canPublish || dirty || exposureChoice[scope] === detail.exposure[scope].visibility} onclick={() => run(() => changeExposure(scope))}>{t('apply')}</Button>
        </div>
      {/each}
    </section>
    {#if MenuSelector&&menuReadable&&!detail.content_key&&(detail.kind==='section'||detail.kind==='page'||detail.kind==='legal')}
      <section class="panel bo-panel">
        {#key detail.id}<MenuSelector contentId={detail.id||null} disabled={busy||moving||!context.canEdit||newIdentity}/>{/key}
        <small>{t('menuSaveSeparate')}</small>
        {#if detail.kind==='page'&&detail.parent_id!==null}<small>{t('attachedMenuHint')}</small>{/if}
      </section>
    {/if}

      </aside>
      <div class="form-main">
        {#if current}
      <section class="panel editor-panel bo-panel">
        {#if pendingLocale}
          <p>{t(newIdentity?'primaryVersion':'newTranslation')}: <strong>{context.languages.find(row=>row.iso_code===editLocale)?.name??editLocale}</strong></p>
        {:else}
          <div class="actions bo-cluster"><strong>{publicationStatus($uiLanguage,current,versioned)}</strong><Button variant="secondary" disabled={busy||dirty} onclick={() => run(reload)}>{t('reload')}</Button></div>
        {/if}
        <h2>{t('sectionTab.info')}</h2>
        <label>{t('titleField')} <input value={form.title} oninput={event=>changeTitle(event.currentTarget.value)} disabled={busy||!context.canEdit} maxlength="255"/></label>
        <label>{t('slug')} <input value={pendingLocale?slugPreview:current.slug} disabled/></label>
        <small>{t(pendingLocale?(slugPreviewFailed?'slugPreviewUnavailable':'slugPreviewHint'):'slugStableHint')}</small>
        {#if detail.kind==='faq'}
          <p>{t('faqHint')}</p>
          {#if saved && saved.faq_items===null}<Alert kind="error">{t('faqLegacy')}</Alert>{/if}
          {#each faqItems as item,index}
            <div class="panel bo-panel">
              <label>{t('faqQuestion')} <input bind:value={item.question} maxlength="500" disabled={busy||!context.canEdit}/></label>
              <label>{t('faqAnswer')} <textarea bind:value={item.answer} maxlength="8000" rows="4" disabled={busy||!context.canEdit}></textarea></label>
              <div class="actions bo-cluster">
                <Button variant="secondary" disabled={busy||!context.canEdit||index===0} onclick={()=>moveFaq(index,-1)}>{t('faqUp')}</Button>
                <Button variant="secondary" disabled={busy||!context.canEdit||index===faqItems.length-1} onclick={()=>moveFaq(index,1)}>{t('faqDown')}</Button>
                <Button variant="secondary" disabled={busy||!context.canEdit} onclick={()=>faqItems=faqItems.filter((_,i)=>i!==index)}>{t('faqRemove')}</Button>
              </div>
            </div>
          {/each}
          <Button variant="secondary" disabled={busy||!context.canEdit||faqItems.length>=100} onclick={()=>faqItems=[...faqItems,{question:'',answer:''}]}>{t('faqAdd')}</Button>
        {:else}
        <RichTextEditor source={form.body} disabled={busy||!context.canEdit} allowSource={context.canEdit&&context.canEditSource===true} label={t('body')} onChange={value=>form.body=value}/>
        <small>{t('bodyHint')}</small>
        {/if}
      </section>
      <section class="panel seo-panel bo-panel">
        <h2>{t('seo')}</h2>
        <label>{t('seoTitle')} <input value={form.seo_title} oninput={event=>changeSeoTitle(event.currentTarget.value)} maxlength="255" disabled={busy||!context.canEdit}/></label>
        <label>{t('seoDescription')} <textarea bind:value={form.seo_description} rows="3" maxlength="4096" disabled={busy||!context.canEdit}></textarea></label>
      </section>
      <section class="panel media-panel bo-panel">
        <div class="media-groups">
          <details open={attachedDocuments.length>0||(!versioned&&detail.kind==='page')}>
            <summary>{t('attachments')}</summary>
            <div class="media-content">
              <p>{t('attachHint')}</p>
              {#if pendingLocale}<small>{t('saveBeforeMedia')}</small>{/if}
              <DocumentUploader language={$uiLanguage} maxBytes={maxDocumentBytes} accept={documentAccept} disabled={busy||!context.canEdit||pendingLocale||attached.length>=50} onUpload={file=>uploadDocument(file)}/>
              {#if availableDocuments.length}
                <DocumentSelector documents={availableDocuments} language={$uiLanguage} disabled={busy||!context.canEdit||pendingLocale||attached.length>=50} onSelect={attach}/>
              {/if}
              {#if attachedDocuments.length}
                <EditorialMediaList items={attachedDocuments} language={$uiLanguage} {busy} canEdit={context.canEdit&&!pendingLocale}
                  heading={t('attachedDocuments')} empty={t('noAttachments')} onPreview={preview} onRemove={detach} onMove={reorderMedia}/>
              {/if}
            </div>
          </details>
          <details open={gallery.length>0||(!versioned&&(detail.kind==='page'||detail.kind==='faq'))}>
            <summary>{t('images')}</summary>
            <section class="media-content" aria-label={t('images')}>
              {#if pendingLocale}<small>{t('saveBeforeMedia')}</small>{/if}
              {#if context.managedImages}
                <label>{t('imageImport')}
                  <input type="file" accept={coverAccept} disabled={busy||!context.canEdit||pendingLocale||attached.length>=50} onchange={event=>importImage(event.currentTarget)}/>
                </label>
              {:else}
                <DocumentUploader language={$uiLanguage} maxBytes={maxDocumentBytes} accept={coverAccept} disabled={busy||!context.canEdit||pendingLocale||attached.length>=50} onUpload={file=>uploadDocument(file)}/>
              {/if}
              {#if gallery.length}
                <EditorialMediaList items={gallery} language={$uiLanguage} {busy} canEdit={context.canEdit&&!pendingLocale}
                  heading={t('attachedImages')} empty={t('noImages')} maxPreviewBytes={maxDocumentBytes} loadPrivatePreview={loadPreview} onPreview={preview} onRemove={detach} onMove={reorderMedia} onChooseCover={supportsCover?chooseCover:undefined} onEditImage={editImage}/>
              {/if}
              {#if availableImages.length}
                <details class="unused-images">
                  <summary>{t('unusedImages')} ({availableImages.length})</summary>
                  <p>{t('unusedImagesHint')}</p>
                  <EditorialMediaList items={availableImages} language={$uiLanguage} {busy} canEdit={context.canEdit&&!pendingLocale} canAttach={attached.length<50}
                    heading={t('unusedImages')} empty={t('noImages')} maxPreviewBytes={maxDocumentBytes} loadPrivatePreview={loadPreview} onPreview={preview} inactive onAttach={addImage} onPurge={requestPurge}/>
                </details>
              {/if}
            </section>
          </details>
          {#if documentCursor}<Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadDocuments(documentCursor))}>{t('moreDocuments')}</Button>{/if}
        </div>
      </section>
      <section class="panel publication-actions bo-panel">
        {#if dirty}<p>{t('unsaved')}</p>{/if}
        <div class="actions bo-cluster"><Button disabled={busy || !context.canEdit || !form.title.trim() || !dirty || (detail.kind==='faq' && !faqValid)} onclick={() => run(save)}>{t('save')}</Button><Button disabled={busy || !context.canPublish || ((dirty||pendingLocale) ? (!context.canEdit || !form.title.trim() || (detail.kind==='faq' && !faqValid)) : publishTarget === null)} onclick={() => run(publish)}>{t('publish')}</Button></div>
        {#if current.published_revision !== null}
          {#if unpublishPending}
            <p>{t('unpublishHint')}</p>
            <div class="actions bo-cluster">
              <Button disabled={busy||!context.canPublish||dirty} onclick={()=>run(unpublish)}>{t('confirmUnpublish')}</Button>
              <Button variant="secondary" disabled={busy} onclick={()=>unpublishPending=false}>{t('cancel')}</Button>
            </div>
          {:else}
            <Button variant="secondary" disabled={busy||!context.canPublish||dirty} onclick={()=>unpublishPending=true}>{t('unpublish')}</Button>
          {/if}
        {/if}
      </section>

        {/if}
      </div>
    </div>
    {#if current&&!pendingLocale}
      {#if historyAvailable}
      <Modal open={historyOpen} title={t('history')} placement="right" onClose={closeHistory}>
        <div class="history-panel">
        {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
        <Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadHistory())}>{t('refresh')}</Button>
        {#if busy&&historyRows.length===0}<p role="status">{t('loading')}</p>{:else if historyRows.length===0}<p>{t('noHistory')}</p>{/if}
        {#each historyRows as row (row.version_number)}
          <div class="entry bo-cluster bo-u-between"><span>{t('officialVersion')} {row.version_number} · {row.published_at} UTC</span><Button variant="secondary" disabled={busy} onclick={()=>run(()=>inspect(row.revision))}>{t('inspect')}</Button></div>
        {/each}
        {#if historyRows.length===50}<Button variant="secondary" disabled={busy} onclick={()=>run(()=>loadHistory(historyRows[49].version_number))}>{t('older')}</Button>{/if}
        {#if inspected}
          <article class="preview"><h3>{inspected.title}</h3>{@html inspected.body}
            {#if inspected.cover}<p>{t('cover')}: {mediaName(inspected.cover)} <Button variant="secondary" disabled={busy} onclick={()=>preview(inspected!.cover!)}>{t('viewCover')}</Button></p>{/if}
            {#if inspected.attachments.length}<h4>{t('attachments')}</h4><ul>{#each inspected.attachments as item (item.id)}<li>{mediaName(item)}</li>{/each}</ul>{/if}
          </article>
          {#if restorePending}
            <p>{t('restoreHint')}</p>
            <div class="actions bo-cluster"><Button disabled={busy||!context.canEdit||dirty} onclick={()=>run(restore)}>{t('confirmRestore')}</Button><Button variant="secondary" disabled={busy} onclick={()=>restorePending=false}>{t('cancel')}</Button></div>
          {:else}
            <Button disabled={busy||!context.canEdit||dirty} onclick={()=>restorePending=true}>{t('restore')}</Button>
          {/if}
        {/if}
        </div>
      </Modal>
      {/if}
      {#if warning}
        <Modal open={true} title={t('imageWarning')} onClose={()=>answerImage(false)}>
          <p>{warning.name} · {warning.data.width} × {warning.data.height} px</p>
          <p>{t('imageWarningHint')}</p>
          <ul>{#each warning.data.insufficient as slot}<li>{t('slot_'+slot)}</li>{/each}</ul>
          <div class="actions bo-cluster">
            <Button variant="secondary" onclick={()=>answerImage(false)}>{t('cancel')}</Button>
            <Button onclick={()=>answerImage(true)}>{t('imageContinue')}</Button>
          </div>
        </Modal>
      {/if}
      <Modal open={purgeItem!==null} title={t('imagePurge')} onClose={closePurge}>
        {#if purgeItem}
          <div class="metadata-form">
            <strong>{mediaName(purgeItem)}</strong>
            <p>{t('imagePurgeHint')}</p>
            {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
            <div class="actions bo-cluster">
              <Button disabled={busy||!context.canEdit} onclick={()=>run(purgeImage)}>{t('confirmDelete')}</Button>
              <Button variant="secondary" disabled={busy} onclick={closePurge}>{t('cancel')}</Button>
            </div>
          </div>
        {/if}
      </Modal>
      <Modal open={metadataItem!==null} title={t('editImageMetadata')} onClose={closeImageMetadata}>
        {#if metadataItem}
          <div class="metadata-form">
            <label>{t('imageDisplayName')} <input bind:value={metadataName} maxlength="255" disabled={busy||!context.canEdit} oninput={()=>metadataError=''}/></label>
            <label>{t('imageAlt')} <textarea bind:value={metadataAlt} maxlength="512" rows="3" disabled={busy||!context.canEdit} oninput={()=>metadataError=''}></textarea></label>
            <small>{t('imageMetadataHint')}</small>
            {#if metadataError}<Alert kind="error">{t(metadataError)}</Alert>{/if}
            <div class="actions bo-cluster">
              <Button disabled={busy||!context.canEdit} onclick={applyImageMetadata}>{t('apply')}</Button>
              <Button variant="secondary" onclick={closeImageMetadata}>{t('cancel')}</Button>
            </div>
          </div>
        {/if}
      </Modal>
      <Modal open={previewDocument!==null} title={t('viewDocument')} onClose={()=>previewDocument=null}>
        {#if previewDocument}
          {#key previewDocument.id}
            <DocumentViewer document={previewDocument} language={$uiLanguage} maxPreviewBytes={maxDocumentBytes} loadPrivatePreview={loadPreview} onDownload={downloadDocument}/>
          {/key}
        {/if}
      </Modal>

    {/if}
      {/if}
    {/if}
  {/if}
</div>

<style>
  .page-heading,.detail-heading { display:grid; gap:var(--bo-space-3); min-width:0; }
  .page-heading h1,.detail-heading h1 { font-size:clamp(1.75rem,4vw,3rem); line-height:1.15; letter-spacing:-.045em; margin:0; overflow-wrap:anywhere; }
  .page-heading p { margin:0; color:var(--bo-muted); line-height:1.5; }
  .detail-heading { padding-bottom:var(--bo-space-1); }
  .form-grid { display:grid; grid-template-columns:minmax(0,320px) minmax(0,1fr); gap:var(--bo-space-5); align-items:start; }
  .form-sidebar,.form-main,.history-panel { display:grid; gap:var(--bo-space-4); min-width:0; align-content:start; }
  .panel { display:grid; gap:var(--bo-space-4); min-width:0;  }
  .panel h2,.panel p { margin-block:0; }
  .panel h2 { font-size:1.2rem; letter-spacing:-.025em; line-height:1.3; }
  .panel p,.panel small { line-height:1.5; }
  .panel small { color:var(--bo-muted); }
  .form-sidebar .panel { gap:var(--bo-space-3); padding:var(--bo-space-5); }
  .form-sidebar .panel h2 { font-size:var(--bo-font-size-base); letter-spacing:-.01em; }
  .editor-panel,.seo-panel { gap:var(--bo-space-5); }
  .form-heading h1 { flex:1 1 260px; order:-1; }
  .form-heading :global(.history-button) { margin-inline-start:auto; }
  .form-heading :global(.history-button svg) { display:block; }
  .media-groups,.media-content {display:grid;gap:var(--bo-space-4);min-width:0;}
  .media-groups details {border:1px solid var(--bo-border);border-radius:var(--bo-radius-control);padding:var(--bo-space-4);}
  .media-groups summary {font-weight:var(--bo-font-weight-bold);cursor:pointer;}
  .media-content {padding-top:var(--bo-space-4);}
  .tabs { gap:var(--bo-space-2); border-bottom:1px solid var(--bo-border); }
  .tabs :global(.bo-button) { border:0; border-bottom:3px solid transparent; border-radius:0; background:transparent; color:var(--bo-text); padding:var(--bo-space-3) var(--bo-space-4); }
  .tabs :global(.bo-button[aria-pressed='true']) { border-bottom-color:var(--bo-primary); font-weight:var(--bo-font-weight-heavy); }
  .tabs :global(.bo-button:disabled) { opacity:.5; }
  .breadcrumbs { font-size:var(--bo-font-size-compact); color:var(--bo-muted); }
  .breadcrumbs :global(.bo-button) { background:transparent; border-color:transparent; color:var(--bo-text); padding-inline:0; }
  .entry { border-top:1px solid var(--bo-border); padding-top:var(--bo-space-3); overflow-wrap:anywhere; }
  label { display:grid; gap:var(--bo-space-2-25); font-size:var(--bo-font-size-label); font-weight:var(--bo-font-weight-bold); letter-spacing:.06em; text-transform:uppercase; }
  input:not([type='checkbox']):not([type='radio']),select,textarea { padding:var(--bo-space-3) 1rem; border:1px solid var(--bo-border); border-radius:var(--bo-radius-control); background:var(--bo-input); color:var(--bo-text); min-width:0; font:inherit; font-weight:400; letter-spacing:normal; text-transform:none; font-size:var(--bo-font-size-base); min-height:var(--bo-control-height); }
  input:disabled,select:disabled,textarea:disabled { opacity:.65; }
  textarea { width:100%; box-sizing:border-box; resize:vertical; }
  .seo-panel textarea { min-height:115px; }
  .exposure-row { align-items:end; }
  .exposure-row label { flex:1; min-width:0; }
  .exposure-row :global(.bo-button) { min-height:var(--bo-control-height); }
  .cover-field { gap:var(--bo-space-3); }
  .unused-images{border:1px dashed var(--bo-border);background:var(--bo-surface-muted);padding:var(--bo-space-3);border-radius:var(--bo-radius-surface);}
  .unused-images summary{font-weight:var(--bo-font-weight-medium);}
  .metadata-form {display:grid;gap:var(--bo-space-4);min-width:0;}
  .metadata-form label {display:grid;gap:var(--bo-space-1-5);}
  .metadata-form input,.metadata-form textarea {width:100%;min-width:0;box-sizing:border-box;}
  .metadata-form small {color:var(--bo-muted);}
  .child-count{display:inline-block;margin-inline-start:var(--bo-space-1-5);border-radius:var(--bo-radius-full);padding:var(--bo-space-0-5) var(--bo-space-2);background:color-mix(in srgb,currentColor 12%,transparent);font-variant-numeric:tabular-nums;}
  .cover-preview { min-width:0; overflow-wrap:anywhere; }
  .cover-preview :global(img) { display:block; width:100%; max-height:16rem; object-fit:contain; border-radius:var(--bo-radius-control); background:var(--bo-surface-muted); }
  .strategy {display:flex;align-items:center;gap:var(--bo-space-2-25);font-size:.95rem;letter-spacing:normal;text-transform:none;font-weight:var(--bo-font-weight-medium);}
  .strategy input { width:18px;height:18px;flex-shrink:0; }
  .preview { overflow-wrap:anywhere; border:1px solid var(--bo-border); padding:var(--bo-space-4); }
  .publication-actions { justify-items:end; }
  .publication-actions .actions { justify-content:flex-end; }
  @media(max-width:1100px) { .form-grid { grid-template-columns:minmax(0,1fr); } .form-main { grid-row:1; } }
  @media(max-width:600px) { .panel { padding:var(--bo-space-4); } .form-heading h1 { flex-basis:100%; } }
  input:focus-visible,select:focus-visible,textarea:focus-visible {outline:var(--bo-focus-width) solid var(--bo-focus);outline-offset:var(--bo-focus-offset);}
</style>
