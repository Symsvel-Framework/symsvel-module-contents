<script lang="ts">
  import {onMount} from 'svelte';
  import {boApi} from '../../api/session';
  import Button from '../../components/Button.svelte';
  import Alert from '../../components/Alert.svelte';
  import {label,errorKey,type Structure,type StructureEntry} from './presentation';
  let {source,sourceParent,generation,language,locale,busy,onMove,onCancel,deleting=false}:{
    source:string;sourceParent:string|null;generation:number;language:string|null;locale:string;busy:boolean;
    onMove:(parent:string|null,generation:number)=>void;onCancel:()=>void;deleting?:boolean;
  }=$props();
  let trail=$state<StructureEntry[]>([]);
  let result=$state<Structure>({generation:0,items:[],next:null});
  let loading=$state(false);
  let ready=$state(false);
  let error=$state('');
  const parent=$derived(trail.at(-1)?.id??null);
  const t=$derived((key:string)=>label(language,key));
  function title(row:StructureEntry){return row.titles?.[locale]||t('untitled')+' · '+row.id.slice(0,8);}
  async function load(path:StructureEntry[],after:string|null=null){
    if(loading||busy)return;
    loading=true;error='';ready=false;
    try{
      const query=new URLSearchParams({kind:'section'});
      const selected=path.at(-1)?.id;
      if(selected)query.set('parent_id',selected);
      if(after)query.set('after',after);
      const next=(await boApi<{data:Structure}>('/apibo/contents/structure?'+query)).data;
      if(next.generation!==generation){error='errors.conflict';return;}
      trail=path;
      result=after?{...next,items:[...result.items,...next.items]}:next;
      ready=true;
    }catch(cause){error=errorKey(cause);}
    finally{loading=false;}
  }
  onMount(()=>{void load([]);});
</script>

<div class="destination">
  <h3>{t('chooseDestination')}</h3>
  <p>{t(deleting?'deleteDestinationHint':'destinationHint')}</p>
  {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
  <nav class="actions" aria-label={t('breadcrumb')}>
    <Button variant="secondary" disabled={loading||busy} onclick={()=>load([])}>{t('rootLocation')}</Button>
    {#each trail as row,index (row.id)}
      <span aria-hidden="true">/</span><Button variant="secondary" disabled={loading||busy} onclick={()=>load(trail.slice(0,index+1))}>{title(row)}</Button>
    {/each}
  </nav>
  {#if ready}
    {#each result.items.filter(row=>row.id!==source) as row (row.id)}
      <div class="entry"><span>{title(row)}</span><Button variant="secondary" disabled={loading||busy} onclick={()=>load([...trail,row])}>{t('open')}</Button></div>
    {/each}
    {#if result.next}<Button variant="secondary" disabled={loading||busy} onclick={()=>load(trail,result.next)}>{t('more')}</Button>{/if}
  {:else if loading}<p role="status">{t('loading')}</p>{/if}
  <div class="actions">
    <Button variant={deleting?'danger':'primary'} disabled={!ready||loading||busy||(!deleting&&parent===sourceParent)} onclick={()=>onMove(parent,generation)}>{t(deleting?'moveAndDelete':'moveHere')}</Button>
    <Button variant="secondary" disabled={busy||loading} onclick={onCancel}>{t('cancel')}</Button>
  </div>
</div>
<style>
  .destination{display:grid;gap:.75rem}
  .actions,.entry{display:flex;align-items:center;gap:.75rem;flex-wrap:wrap}
  .entry{justify-content:space-between;border-top:1px solid var(--bo-border);padding-top:.5rem;overflow-wrap:anywhere}
</style>
