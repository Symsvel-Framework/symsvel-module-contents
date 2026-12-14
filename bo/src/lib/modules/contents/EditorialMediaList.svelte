<script lang="ts">
  import Button from '../../components/Button.svelte';
  import DocumentViewer from '../documents/DocumentViewer.svelte';
  import type {DocumentItem} from '../documents/types';
  import {label,mediaName,type Attachment} from './presentation';
  let {items,language,busy,canEdit,heading,empty,onPreview,onRemove,onMove,loadPrivatePreview,maxPreviewBytes=0,onChooseCover,onEditImage,inactive=false,onAttach,onPurge,canAttach=true}:{
    items:Attachment[];language:string|null;busy:boolean;canEdit:boolean;heading:string;empty:string;
    loadPrivatePreview?:(item:DocumentItem,signal:AbortSignal)=>Promise<Blob>;maxPreviewBytes?:number;
    onChooseCover?:(item:Attachment)=>void;
    onEditImage?:(item:Attachment)=>void;
    inactive?:boolean;canAttach?:boolean;onAttach?:(item:Attachment)=>void;onPurge?:(item:Attachment)=>void;
    onPreview:(item:Attachment)=>void;onRemove?:(item:Attachment)=>void;onMove?:(source:string,target:string,after:boolean)=>void;
  }=$props();
  let selected=$state<string|null>(null);
  let pointer=$state(false);
  let preview=$state<{id:string;after:boolean}|null>(null);
  const t=$derived((key:string)=>label(language,key));
  const sortable=$derived(!inactive&&!!onMove&&canEdit&&!busy&&items.length>1);
  function clear(){selected=null;pointer=false;preview=null;}
  function valid(id:string){return sortable&&selected!==null&&selected!==id&&items.some(row=>row.id===selected)&&items.some(row=>row.id===id);}
  function choose(id:string){const same=selected===id&&!pointer;clear();if(sortable&&!same)selected=id;}
  function start(event:DragEvent,id:string){
    if(!sortable||!event.dataTransfer){event.preventDefault();return;}
    clear();selected=id;pointer=true;
    event.dataTransfer.effectAllowed='move';event.dataTransfer.setData('text/plain',id);
  }
  function side(event:DragEvent){const rect=(event.currentTarget as HTMLElement).getBoundingClientRect();return event.clientX>=rect.left+rect.width/2;}
  function over(event:DragEvent,id:string){
    if(!pointer||!valid(id)){preview=null;return;}
    event.preventDefault();if(event.dataTransfer)event.dataTransfer.dropEffect='move';preview={id,after:side(event)};
  }
  function drop(id:string,after:boolean){
    if(!valid(id)||selected===null)return;
    const source=selected;clear();onMove?.(source,id,after);
  }
  function nativeDrop(event:DragEvent,id:string){
    if(!pointer||!valid(id))return;
    event.preventDefault();drop(id,side(event));
  }
  function leave(event:DragEvent){if(event.relatedTarget instanceof Node&&(event.currentTarget as HTMLElement).contains(event.relatedTarget))return;preview=null;}
  $effect(()=>{if(!sortable||!items.some(row=>row.id===selected))clear();});
</script>

<section class="media-list" aria-label={heading}>
  <h3>{heading}</h3>
  {#if sortable}<small>{t('mediaReorderHint')}</small>{/if}
  {#if selected&&!pointer}<Button variant="secondary" onclick={clear}>{t('cancel')}</Button>{/if}
  {#if !items.length}<p>{empty}</p>{/if}
  <div class="media-cards">
  {#each items as item (item.id)}
    <div class="media-row" class:inactive role="group" aria-label={mediaName(item)}
      class:source={pointer&&selected===item.id} class:before={preview?.id===item.id&&!preview.after}
      class:after={preview?.id===item.id&&preview.after}
      ondragover={event=>over(event,item.id)} ondrop={event=>nativeDrop(event,item.id)} ondragleave={leave}>
      {#if inactive}<small class="inactive-label">{t('imageUnused')}</small>{/if}
      {#if !inactive&&items.length>1}<div class="media-top"><Button variant="secondary" class="handle" disabled={!sortable} draggable={sortable}
          aria-label={t('drag')+' : '+mediaName(item)} aria-pressed={selected===item.id}
          ondragstart={event=>start(event,item.id)} ondragend={clear} onclick={()=>choose(item.id)}><span aria-hidden="true">⠿</span></Button></div>{/if}
      {#if loadPrivatePreview}
        <DocumentViewer document={item} {language} {loadPrivatePreview} {maxPreviewBytes} onPreview={()=>onPreview(item)} thumbnail/>
      {:else}
        <div class="document-icon"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" aria-hidden="true"><path d="M5 2h9l5 5v15H5z M14 2v6h5 M8 13h8 M8 17h8"/></svg></div>
      {/if}
      <span class="filename">{mediaName(item)}</span>
      {#if item.alt}<small>{item.alt}</small>{/if}
      {#if inactive&&item.canPurge===false}<small>{t('imageProtected')}</small>{/if}
      <div class="actions">
        <Button variant="secondary" disabled={busy} onclick={()=>{clear();onPreview(item);}}>{t('mediaView')}</Button>
        {#if onRemove&&!inactive}<Button variant="secondary" disabled={busy||!canEdit} onclick={()=>{clear();onRemove?.(item);}}>{t('mediaDelete')}</Button>{/if}
        {#if onAttach&&inactive}<Button variant="secondary" disabled={busy||!canEdit||!canAttach} onclick={()=>onAttach?.(item)}>{t('imageAttach')}</Button>{/if}
        {#if onPurge&&inactive&&item.canPurge===true}<Button variant="secondary" disabled={busy||!canEdit} onclick={()=>onPurge?.(item)}>{t('imagePurge')}</Button>{/if}
        {#if onEditImage}<Button variant="secondary" disabled={busy||!canEdit} onclick={()=>{clear();onEditImage?.(item);}}>{t('editImageMetadata')}</Button>{/if}
        {#if onChooseCover}<Button variant="secondary" disabled={busy||!canEdit} onclick={()=>{clear();onChooseCover?.(item);}}>{t('mediaChooseCover')}</Button>{/if}
      </div>
      {#if selected&&!pointer&&valid(item.id)}
        <div class="actions">
          <Button variant="secondary" onclick={()=>drop(item.id,false)}>{t('dropBefore')}</Button>
          <Button variant="secondary" onclick={()=>drop(item.id,true)}>{t('dropAfter')}</Button>
        </div>
      {/if}
    </div>
  {/each}
  </div>
</section>
<style>
  .media-list,.media-row{display:grid;gap:.75rem;min-width:0;}
  .media-list h3,.media-list p{margin:0;}
  .media-list h3{font-size:1rem;}
  .media-list small{color:var(--bo-muted);}
  .media-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,13rem),1fr));gap:.75rem;align-items:start;}
  .media-row{border:1px solid var(--bo-border);border-radius:var(--bo-radius-surface,6px);padding:.75rem;align-content:start;background:var(--bo-surface);}
  .media-row.inactive{background:var(--bo-surface-muted);border-style:dashed;}
  .inactive :global(img){filter:grayscale(1);opacity:.65;}
  .inactive-label{font-weight:600;}
  .media-top{display:flex;justify-content:flex-end;}
  .document-icon{display:grid;place-items:center;min-height:4rem;background:var(--bo-surface-muted);border-radius:var(--bo-radius-control,4px);}
  .actions{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;}
  .filename{flex:1;overflow-wrap:anywhere;min-width:0;}
  .media-top :global(.handle){cursor:grab;font-size:1.25rem;line-height:1;padding:.25rem .5rem;}
  .media-top :global(.handle:disabled){cursor:default;}
  .source{opacity:.55;}
  .before{box-shadow:inset 3px 0 0 var(--bo-primary);}
  .after{box-shadow:inset -3px 0 0 var(--bo-primary);}
</style>
