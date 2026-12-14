<script lang="ts">
  import {onMount} from 'svelte';
  import {acceptanceCopy,listAcceptances,getAcceptance,acceptanceMedia,type AcceptanceSummary,type AcceptanceProof,type AcceptanceMedia} from './acceptances';
  let {language}:{language:string}=$props();
  let items=$state<AcceptanceSummary[]>([]);
  let next=$state<string|null>(null);
  let selected=$state<AcceptanceSummary|null>(null);
  let proof=$state<AcceptanceProof|null>(null);
  let busy=$state(false);
  let ready=$state(false);
  let failed=$state(false);
  let request:AbortController|null=null;
  export function canLeave():boolean { return true; }
  const t=(key:Parameters<typeof acceptanceCopy>[1])=>acceptanceCopy(language,key);
  async function run(operation:(signal:AbortSignal)=>Promise<void>){
    if(busy)return;
    const controller=new AbortController();request=controller;busy=true;failed=false;
    try{await operation(controller.signal);}catch{if(!controller.signal.aborted)failed=true;}
    finally{if(!controller.signal.aborted){busy=false;ready=true;}}
  }
  async function load(after:string|null=null){
    if(!after){items=[];next=null;selected=null;proof=null;}
    await run(async signal=>{
      const result=await listAcceptances(after,signal);
      if(!signal.aborted){items=after?[...items,...result.items]:result.items;next=result.next;}
    });
  }
  async function view(row:AcceptanceSummary){
    selected=null;proof=null;
    await run(async signal=>{
      const result=await getAcceptance(row,signal);
      if(!signal.aborted){selected=row;proof=result;}
    });
  }
  async function download(row:AcceptanceSummary,item:AcceptanceMedia){
    await run(async signal=>{
      const blob=await acceptanceMedia(row,item,signal);
      if(signal.aborted)return;
      const url=URL.createObjectURL(blob);
      try{
        const link=document.createElement('a');link.href=url;link.download=item.originalName;
        document.body.append(link);link.click();link.remove();
      }finally{setTimeout(()=>URL.revokeObjectURL(url),1000);}
    });
  }
  onMount(()=>{void load();return ()=>request?.abort();});
</script>
<section class="acceptances">
  <h2>{t('acceptanceTitle')}</h2>
  <p>{t('acceptanceIntro')}</p>
  <div><button type="button" disabled={busy} onclick={()=>load()}>{t('acceptanceRefresh')}</button></div>
  {#if failed}<p role="alert">{t('acceptanceUnavailable')}</p>{/if}
  {#if busy}<p role="status">{t('loading')}</p>{/if}
  {#if proof&&selected}
    <article lang={proof.locale}>
      <h3>{proof.snapshot.title}</h3>
      <p>{t('acceptanceVersion')} {proof.version_number} · {t('acceptanceLanguage')}: {proof.locale}</p>
      <p>{t('acceptanceDate')}: <time datetime={proof.accepted_at}>{proof.accepted_at}</time></p>
      {#if proof.snapshot.kind==='faq'&&proof.snapshot.faq_items}
        {#each proof.snapshot.faq_items as item}<h4>{item.question}</h4><p class="faq-answer">{item.answer}</p>{/each}
      {:else}
        <div class="accepted-body">{@html proof.snapshot.body}</div>
      {/if}
      {#if proof.snapshot.cover||proof.snapshot.attachments.length}
        <h4>{t('attachments')}</h4>
        <ul>{#each [ ...(proof.snapshot.cover?[proof.snapshot.cover]:[]), ...proof.snapshot.attachments] as item (item.id)}
          <li>{item.displayName??item.originalName}{#if item.alt} <span>({item.alt})</span>{/if} <button type="button" disabled={busy} onclick={()=>download(selected!,item)}>{t('acceptanceDownload')}</button></li>
        {/each}</ul>
      {/if}
      <button type="button" disabled={busy} onclick={()=>{proof=null;selected=null;}}>{t('acceptanceClose')}</button>
    </article>
  {:else}
    {#if ready&&!busy&&!failed&&items.length===0}<p>{t('acceptanceEmpty')}</p>{/if}
    {#each items as item (item.content_id+':'+item.locale+':'+item.version_number)}
      <article>
        <h3>{item.title}</h3>
        <p>{t('acceptanceVersion')} {item.version_number} · {t('acceptanceLanguage')}: {item.locale}</p>
        <p>{t('acceptanceDate')}: <time datetime={item.accepted_at}>{item.accepted_at}</time></p>
        <button type="button" disabled={busy} onclick={()=>view(item)}>{t('acceptanceView')}</button>
      </article>
    {/each}
    {#if next!==null}<button type="button" disabled={busy} onclick={()=>load(next)}>{t('more')}</button>{/if}
  {/if}
</section>
<style>
  .acceptances{display:grid;gap:1rem;min-width:0}
  h2,h3,h4,p{margin:0}
  article{display:grid;gap:.75rem;border:1px solid currentColor;border-radius:.5rem;padding:1rem;overflow-wrap:anywhere}
  button{font:inherit;padding:.5rem .75rem;border:1px solid currentColor;border-radius:.4rem;cursor:pointer}
  button:disabled{opacity:.55;cursor:default}
  .faq-answer{white-space:pre-wrap}
  .accepted-body :global(pre){overflow:auto;max-width:100%}
</style>
