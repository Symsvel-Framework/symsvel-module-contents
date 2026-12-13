<script lang="ts">
  import Button from '../../components/Button.svelte';
  import {label,contentTitle,insertionBefore,type Structure,type Kind,type StructureEntry} from './presentation';
  let {collection,kind,parent,language,locale,busy,canEdit,onOpen,onCreate,onRefresh,onMore,onMove}:{
    collection:Structure;kind:Kind;parent:string|null;language:string|null;locale:string;
    busy:boolean;canEdit:boolean;onOpen:(id:string)=>void;onCreate:()=>void;onRefresh:()=>void;onMore:()=>void;
    onMove:(id:string,before:string|null,generation:number)=>void;
  }=$props();
  let selected=$state<string|null>(null);
  let pointer=$state(false);
  let preview=$state<{id:string;after:boolean}|null>(null);
  const t=$derived((key:string)=>label(language,key));
  const sortable=$derived(canEdit&&!busy&&(kind==='section'||kind==='page'));
  function clear(){selected=null;pointer=false;preview=null;}
  function start(event:DragEvent,id:string){
    if(!sortable||!event.dataTransfer){event.preventDefault();return;}
    clear();selected=id;pointer=true;
    event.dataTransfer.effectAllowed='move';event.dataTransfer.setData('text/plain',id);
  }
  function choose(id:string){const same=selected===id&&!pointer;clear();if(sortable&&!same)selected=id;}
  function destination(id:string,after:boolean){
    if(!sortable||selected===null)return undefined;
    return insertionBefore(collection.items,selected,id,after,collection.next);
  }
  function side(event:DragEvent){const rect=(event.currentTarget as HTMLElement).getBoundingClientRect();return event.clientY>=rect.top+rect.height/2;}
  function over(event:DragEvent,id:string){
    if(!pointer)return;
    const after=side(event);
    if(destination(id,after)===undefined){preview=null;return;}
    event.preventDefault();if(event.dataTransfer)event.dataTransfer.dropEffect='move';preview={id,after};
  }
  function drop(id:string,after:boolean){
    const before=destination(id,after);
    if(before===undefined||selected===null)return;
    const source=selected;clear();onMove(source,before,collection.generation);
  }
  function nativeDrop(event:DragEvent,id:string){
    if(!pointer||destination(id,side(event))===undefined)return;
    event.preventDefault();drop(id,side(event));
  }
  function leave(event:DragEvent){if(event.relatedTarget instanceof Node&&(event.currentTarget as HTMLElement).contains(event.relatedTarget))return;preview=null;}
  function title(row:StructureEntry){return contentTitle(locale,row,language);}
  function refresh(){clear();onRefresh();}
  $effect(()=>{if(busy||!collection.items.some(row=>row.id===selected)){clear();}});
</script>

<section class="collection">
  <header class="actions">
    <h2>{t(parent?'sectionTab.'+kind:'collections.'+kind)}</h2>
    <Button disabled={busy||!canEdit} onclick={()=>{clear();onCreate();}}>{t('createKind.'+kind)}</Button>
    <Button variant="secondary" disabled={busy} onclick={refresh}>{t('refresh')}</Button>
  </header>
  {#if sortable}<small>{t('reorderHint')}</small>{/if}
  {#if selected&&!pointer}<Button variant="secondary" onclick={clear}>{t('cancel')}</Button>{/if}
  {#if !collection.items.length}<p>{t(busy?'loading':'none')}</p>{/if}
  {#each collection.items as row (row.id)}
    <div class="collection-row" role="group" aria-label={title(row)}
      class:source={pointer&&selected===row.id}
      class:before={preview?.id===row.id&&!preview.after}
      class:after={preview?.id===row.id&&preview.after}
      ondragover={event=>over(event,row.id)} ondrop={event=>nativeDrop(event,row.id)} ondragleave={leave}>
      <div class="actions">
        {#if kind==='section'||kind==='page'}
          <button type="button" class="handle" disabled={!sortable} draggable={sortable} aria-label={t('drag')+' : '+title(row)} aria-pressed={selected===row.id}
            ondragstart={event=>start(event,row.id)} ondragend={clear} onclick={()=>choose(row.id)}><span aria-hidden="true">⠿</span></button>
        {/if}
        <strong>{title(row)}</strong>
        <Button variant="secondary" disabled={busy} onclick={()=>{clear();onOpen(row.id);}}>{t('open')}</Button>
      </div>
      {#if selected&&!pointer}
        <div class="actions">
          {#if destination(row.id,false)!==undefined}<Button variant="secondary" onclick={()=>drop(row.id,false)}>{t('dropBefore')}</Button>{/if}
          {#if destination(row.id,true)!==undefined}<Button variant="secondary" onclick={()=>drop(row.id,true)}>{t('dropAfter')}</Button>{/if}
        </div>
      {/if}
    </div>
  {/each}
  {#if collection.next}<Button variant="secondary" disabled={busy} onclick={()=>{clear();onMore();}}>{t('more')}</Button>{/if}
</section>
<style>
  .collection {display:grid;gap:0;padding:1.5rem;border:1px solid var(--bo-border);border-radius:var(--bo-radius-surface,6px);background:var(--bo-surface);min-width:0;}
  .collection header {padding-bottom:1rem;}
  .collection header h2 {font-size:1.2rem;letter-spacing:-.025em;margin:0;}
  .collection > small {color:var(--bo-muted);padding-bottom:1rem;}
  .collection > :global(button) {justify-self:start;margin-block:.5rem;}
  .actions {display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;}
  header h2,.collection-row strong {flex:1;overflow-wrap:anywhere;}
  .collection-row {border-top:1px solid var(--bo-border);padding:1rem 0;display:grid;gap:.5rem;min-width:0;}
  .handle {cursor:grab;font-size:1.4rem;line-height:1;padding:.35rem .6rem;border:1px solid var(--bo-border);border-radius:var(--bo-radius-control,4px);color:var(--bo-text);background:var(--bo-surface);min-height:36px;}
  .handle:disabled{cursor:default;}
  .source{opacity:0.55;}
  .before{box-shadow:inset 0 3px 0 var(--bo-primary,#087d92);}
  .after{box-shadow:inset 0 -3px 0 var(--bo-primary,#087d92);}
</style>
