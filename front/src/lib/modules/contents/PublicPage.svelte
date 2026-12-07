<script lang="ts">
  import { generatedTranslation } from '../../i18n/generated-translations';
  import { fetchPage, type EditorialPage } from './public-page';
  let {locale,slug}: {locale:string;slug:string}=$props();
  let state=$state<'loading'|'ready'|'unavailable'>('loading');
  let content=$state<EditorialPage|null>(null);
  let retry=$state(0);
  const t=(key:string)=>generatedTranslation(locale,'front.contents.'+key)??'';
  $effect(()=>{
    const requestedLocale=locale,requestedSlug=slug;
    void retry;
    const controller=new AbortController();
    content=null;state='loading';
    void fetchPage(requestedLocale,requestedSlug,controller.signal).then(result=>{
      if(!controller.signal.aborted){content=result;state='ready';}
    }).catch(()=>{if(!controller.signal.aborted)state='unavailable';});
    return ()=>controller.abort();
  });
</script>
<svelte:head>
  {#if content}<title>{content.seo_title || content.title}</title><meta name="description" content={content.seo_description}/>{/if}
</svelte:head>
{#if state==='ready'&&content}
  <article lang={content.locale} class="editorial-page"><h1>{content.title}</h1><div class="editorial-body">{@html content.body}</div></article>
{:else if state==='loading'}
  <p role="status">{t('loading')}</p>
{:else}
  <p role="status">{t('unavailable')}</p><button type="button" onclick={()=>retry++}>{t('retry')}</button>
{/if}
<style>
  .editorial-page{max-width:70rem;margin:auto;padding:1.5rem;overflow-wrap:anywhere}
  .editorial-body{line-height:1.65}
  .editorial-body :global(pre){overflow:auto;max-width:100%}
</style>
