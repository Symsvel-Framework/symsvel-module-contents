<script lang="ts">
  import { generatedTranslation } from '../../i18n/generated-translations';
  import { fetchPage, attachmentUrl, coverUrl, variantUrl, editorialHref, fetchChildren, type ChildPage, type EditorialPage } from './public-page';
  import fr from '../../translations/contents/fr';
  import en from '../../translations/contents/en';
  let {locale,slug}: {locale:string;slug:string}=$props();
  let status=$state<'loading'|'ready'|'unavailable'>('loading');
  let content=$state<EditorialPage|null>(null);
  let retry=$state(0);
  let sections=$state<ChildPage|null>(null);
  let articles=$state<ChildPage|null>(null);
  let pending=$state<'section'|'page'|null>(null);
  let childError=$state(false);
  let request:AbortController|null=null;
  const cover=$derived(content?coverUrl(content):null);
  const gallery=$derived(content?.attachments?.filter(item=>item.variants!==undefined&&variantUrl(item,'list'))??[]);
  const downloads=$derived(content?.attachments?.filter(item=>item.variants===undefined)??[]);
  const dictionaries:Record<string,Readonly<Record<keyof typeof en,string>>>={fr,en};
  const t=(key:keyof typeof en)=>generatedTranslation(locale,'front.contents.'+key)??dictionaries[locale.toLowerCase().split(/[-_]/)[0]]?.[key]??en[key];
  async function more(kind:'section'|'page'){
    const group=kind==='section'?sections:articles;
    if(pending||!content||!request||!group||group.next===null)return;
    const controller=request,owner=content.id;
    pending=kind;childError=false;
    try{
      const next=await fetchChildren(content.locale,owner,kind,group.next,controller.signal);
      if(controller.signal.aborted||content?.id!==owner)return;
      const seen=new Set(group.items.map(row=>row.id));
      const combined={...next,items:[...group.items,...next.items.filter(row=>!seen.has(row.id))]};
      if(kind==='section')sections=combined;else articles=combined;
    }catch{if(!controller.signal.aborted)childError=true;}
    finally{if(!controller.signal.aborted)pending=null;}
  }
  $effect(()=>{
    const requestedLocale=locale,requestedSlug=slug;
    void retry;
    const controller=new AbortController();
    request=controller;content=null;sections=null;articles=null;pending=null;childError=false;status='loading';
    void fetchPage(requestedLocale,requestedSlug,controller.signal).then(result=>{
      if(!controller.signal.aborted){content=result;sections=result.navigation?.sections??null;articles=result.navigation?.articles??null;status='ready';}
    }).catch(()=>{if(!controller.signal.aborted)status='unavailable';});
    return ()=>controller.abort();
  });
</script>
<svelte:head>
  {#if content}<title>{content.seo_title || content.title}</title><meta name="description" content={content.seo_description}/>{/if}
</svelte:head>
{#if status==='ready'&&content}
  <article lang={content.locale} class="editorial-page">
    {#if content.navigation?.parent}
      {@const href=editorialHref(content.locale,content.navigation.parent)}
      {#if href}<nav aria-label={t('parentSection')}><a {href}>{content.navigation.parent.title}</a></nav>{/if}
    {/if}
    <h1>{content.title}</h1>
    {#if cover}<img class="editorial-cover" src={cover} alt={content.cover?.alt??''} decoding="async" referrerpolicy="no-referrer"/>{/if}{#if content.kind==='faq' && Array.isArray(content.faq_items)}<div class="editorial-body">{#each content.faq_items as item}<details><summary>{item.question}</summary><p class="faq-answer">{item.answer}</p></details>{/each}</div>{:else}<div class="editorial-body">{@html content.body}</div>{/if}
    {#if content.kind==='section'}
      {#each [{kind:'section' as const,group:sections,key:'subsections' as const},{kind:'page' as const,group:articles,key:'articles' as const}] as entry (entry.kind)}
        {#if entry.group&&(entry.group.items.length||entry.group.next!==null)}
          <section class="editorial-children">
            <h2>{t(entry.key)}</h2>
            <ul>{#each entry.group.items as item (item.id)}{@const href=editorialHref(content.locale,item)}{#if href}<li><a {href}>{item.title}</a></li>{/if}{/each}</ul>
            {#if entry.group.next!==null}<button type="button" disabled={pending!==null} onclick={()=>more(entry.kind)}>{t(pending===entry.kind?'loading':'more')}</button>{/if}
          </section>
        {/if}
      {/each}
      {#if childError}<p role="alert">{t('childrenUnavailable')}</p>{/if}
    {/if}
    {#if gallery.length}
      <section><h2>{t('gallery')}</h2><div class="editorial-gallery">
        {#each gallery as item (item.id)}
          {@const src=variantUrl(item,'list')}
          {@const href=variantUrl(item,'modal')}
          {#if src}
            <figure>
              {#if href}<a {href} rel="noreferrer" referrerpolicy="no-referrer" aria-label={item.displayName??item.originalName}><img {src} alt={item.alt??''} loading="lazy" decoding="async" referrerpolicy="no-referrer"/></a>
              {:else}<img {src} alt={item.alt??''} loading="lazy" decoding="async" referrerpolicy="no-referrer"/>{/if}
              <figcaption>{item.displayName??item.originalName}</figcaption>
            </figure>
          {/if}
        {/each}
      </div></section>
    {/if}
    {#if downloads.length}
      <section><h2>{t('attachments')}</h2><ul>{#each downloads as item (item.id)}{@const href=attachmentUrl(content,item)}{#if href}<li><a {href} rel="noreferrer" referrerpolicy="no-referrer">{item.displayName??item.originalName}</a></li>{/if}{/each}</ul></section>
    {/if}
  </article>
{:else if status==='loading'}
  <p role="status">{t('loading')}</p>
{:else}
  <p role="status">{t('unavailable')}</p><button type="button" onclick={()=>retry++}>{t('retry')}</button>
{/if}
<style>
  .editorial-page{max-width:70rem;margin:auto;padding:1.5rem;overflow-wrap:anywhere}
  .editorial-cover{display:block;width:100%;height:auto;max-height:28rem;object-fit:contain;margin-block:1rem;}
  .editorial-children{margin-block:1.5rem;}
  .editorial-children li{margin-block:.5rem;}
  .editorial-gallery{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,14rem),1fr));gap:1rem}
  .editorial-gallery figure{margin:0;min-width:0}
  .editorial-gallery img{display:block;width:100%;height:auto;object-fit:contain}
  .editorial-body{line-height:1.65}
  details{padding-block:0.75rem;border-bottom:1px solid currentColor}
  summary{cursor:pointer;font-weight:600}
  .faq-answer{white-space:pre-wrap}
  .editorial-body :global(pre){overflow:auto;max-width:100%}
</style>
