<script lang="ts">
  import { generatedTranslation } from '../../i18n/generated-translations';
  import { fetchPage, attachmentUrl, coverUrl, type EditorialPage } from './public-page';
  import fr from '../../translations/contents/fr';
  import en from '../../translations/contents/en';
  let {locale,slug}: {locale:string;slug:string}=$props();
  let status=$state<'loading'|'ready'|'unavailable'>('loading');
  let content=$state<EditorialPage|null>(null);
  let retry=$state(0);
  const cover=$derived(content?coverUrl(content):null);
  const t=(key:keyof typeof en)=>generatedTranslation(locale,'front.contents.'+key)??(locale.toLowerCase().split(/[-_]/)[0]==='fr'?fr[key]:en[key]);
  $effect(()=>{
    const requestedLocale=locale,requestedSlug=slug;
    void retry;
    const controller=new AbortController();
    content=null;status='loading';
    void fetchPage(requestedLocale,requestedSlug,controller.signal).then(result=>{
      if(!controller.signal.aborted){content=result;status='ready';}
    }).catch(()=>{if(!controller.signal.aborted)status='unavailable';});
    return ()=>controller.abort();
  });
</script>
<svelte:head>
  {#if content}<title>{content.seo_title || content.title}</title><meta name="description" content={content.seo_description}/>{/if}
</svelte:head>
{#if status==='ready'&&content}
  <article lang={content.locale} class="editorial-page">
    <h1>{content.title}</h1>
    {#if cover}<img class="editorial-cover" src={cover} alt="" decoding="async" referrerpolicy="no-referrer"/>{/if}{#if content.kind==='faq' && Array.isArray(content.faq_items)}<div class="editorial-body">{#each content.faq_items as item}<details><summary>{item.question}</summary><p class="faq-answer">{item.answer}</p></details>{/each}</div>{:else}<div class="editorial-body">{@html content.body}</div>{/if}
    {#if content.attachments?.length}
      <section><h2>{t('attachments')}</h2><ul>{#each content.attachments as item (item.id)}{@const href=attachmentUrl(content,item)}{#if href}<li><a {href} rel="noreferrer" referrerpolicy="no-referrer">{item.originalName}</a></li>{/if}{/each}</ul></section>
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
  .editorial-body{line-height:1.65}
  details{padding-block:0.75rem;border-bottom:1px solid currentColor}
  summary{cursor:pointer;font-weight:600}
  .faq-answer{white-space:pre-wrap}
  .editorial-body :global(pre){overflow:auto;max-width:100%}
</style>
