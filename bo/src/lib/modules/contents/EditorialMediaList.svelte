<script lang="ts">
  import Button from '../../components/Button.svelte';
  import {label,type Attachment} from './presentation';
  let {items,language,busy,canEdit,heading,empty,onPreview,onRemove,onMove}:{
    items:Attachment[];language:string|null;busy:boolean;canEdit:boolean;heading:string;empty:string;
    onPreview:(item:Attachment)=>void;onRemove:(item:Attachment)=>void;onMove:(source:string,target:string,after:boolean)=>void;
  }=$props();
  let selected=$state<string|null>(null);
  let pointer=$state(false);
  let preview=$state<{id:string;after:boolean}|null>(null);
  const t=$derived((key:string)=>label(language,key));
  const sortable=$derived(canEdit&&!busy&&items.length>1);
  function clear(){selected=null;pointer=false;preview=null;}
  function valid(id:string){return sortable&&selected!==null&&selected!==id&&items.some(row=>row.id===selected)&&items.some(row=>row.id===id);}
  function choose(id:string){const same=selected===id&&!pointer;clear();if(sortable&&!same)selected=id;}
  function start(event:DragEvent,id:string){
    if(!sortable||!event.dataTransfer){event.preventDefault();return;}
    clear();selected=id;pointer=true;
    event.dataTransfer.effectAllowed='move';event.dataTransfer.setData('text/plain',id);
  }
  function side(event:DragEvent){const rect=(event.currentTarget as HTMLElement).getBoundingClientRect();return event.clientY>=rect.top+rect.height/2;}
  function over(event:DragEvent,id:string){
    if(!pointer||!valid(id)){preview=null;return;}
    event.preventDefault();if(event.dataTransfer)event.dataTransfer.dropEffect='move';preview={id,after:side(event)};
  }
  function drop(id:string,after:boolean){
    if(!valid(id)||selected===null)return;
    const source=selected;clear();onMove(source,id,after);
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
  {#each items as item (item.id)}
    <div class="media-row" role="group" aria-label={item.originalName}
      class:source={pointer&&selected===item.id} class:before={preview?.id===item.id&&!preview.after}
      class:after={preview?.id===item.id&&preview.after}
      ondragover={event=>over(event,item.id)} ondrop={event=>nativeDrop(event,item.id)} ondragleave={leave}>
      <div class="actions">
        {#if items.length>1}<button type="button" class="handle" disabled={!sortable} draggable={sortable}
          aria-label={t('drag')+' : '+item.originalName} aria-pressed={selected===item.id}
          ondragstart={event=>start(event,item.id)} ondragend={clear} onclick={()=>choose(item.id)}><span aria-hidden="true">⠿</span></button>{/if}
        <span class="filename">{item.originalName}</span>
        <Button variant="secondary" disabled={busy} onclick={()=>{clear();onPreview(item);}}>{t('viewDocument')}</Button>
        <Button variant="secondary" disabled={busy||!canEdit} onclick={()=>{clear();onRemove(item);}}>{t('detach')}</Button>
      </div>
      {#if selected&&!pointer&&valid(item.id)}
        <div class="actions">
          <Button variant="secondary" onclick={()=>drop(item.id,false)}>{t('dropBefore')}</Button>
          <Button variant="secondary" onclick={()=>drop(item.id,true)}>{t('dropAfter')}</Button>
        </div>
      {/if}
    </div>
  {/each}
</section>
<style>
  .media-list,.media-row{display:grid;gap:.5rem;min-width:0;}
  .media-row{border:1px solid var(--bo-border);border-radius:8px;padding:.75rem;}
  .actions{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;}
  .filename{flex:1;overflow-wrap:anywhere;min-width:0;}
  .handle{cursor:grab;font-size:1.6rem;line-height:1;padding:.35rem .6rem;}
  .handle:disabled{cursor:default;}
  .source{opacity:.55;}
  .before{box-shadow:inset 0 3px 0 var(--bo-primary);}
  .after{box-shadow:inset 0 -3px 0 var(--bo-primary);}
</style>
