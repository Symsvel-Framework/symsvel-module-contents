import { api, apiBaseUrl } from '../../api/client';
export type PublicAttachment = {id:string;originalName:string;mimeType:string;size:number;visibility:'private'};
export type EditorialPage = { cover?: PublicAttachment|null; attachments?: PublicAttachment[]; faq_items?: {question:string;answer:string}[] | null; id:string; kind:string; locale:string; slug:string; revision:number; title:string; body:string; seo_title:string; seo_description:string };
export async function fetchPage(locale:string,slug:string,signal:AbortSignal):Promise<EditorialPage>{
  if(!/^[a-z]{2,4}$/.test(locale)||slug.length>160||!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug)) throw new Error('Invalid content path');
  const path='/apiopen/contents/app/'+encodeURIComponent(locale)+'/pages/'+encodeURIComponent(slug);
  const {data}=await api<{data: EditorialPage}>(path, { public: true, signal, cache: 'no-store' });
  if(!data || data.locale!==locale || data.slug!==slug || typeof data.title!=='string' || typeof data.body!=='string' || typeof data.seo_title!=='string' || typeof data.seo_description!=='string') throw new Error('Invalid content response');
  return data;
}

/** A navigation download, not a credentialed public binary fetch. */
export function attachmentUrl(page:EditorialPage,item:PublicAttachment):string|null {
  if(!/^[a-f0-9]{32}$/.test(page.id)||!/^[a-f0-9]{32}$/.test(item.id)||!/^[a-z]{2,4}$/.test(page.locale)||!Number.isSafeInteger(page.revision)||page.revision<1)return null;
  return apiBaseUrl()+'/apiopen/contents/app/'+page.locale+'/id/'+page.id+'/revisions/'+page.revision+'/documents/'+item.id;
}

/** Only a published revision's explicit raster cover can be embedded. */
export function coverUrl(page:EditorialPage):string|null {
  const item=page.cover;
  if(!item||!['image/jpeg','image/png','image/gif','image/webp','image/avif'].includes(item.mimeType))return null;
  if(!/^[a-f0-9]{32}$/.test(page.id)||!/^[a-f0-9]{32}$/.test(item.id)||!/^[a-z]{2,4}$/.test(page.locale)||!Number.isSafeInteger(page.revision)||page.revision<1)return null;
  return apiBaseUrl()+'/apiopen/contents/app/'+page.locale+'/id/'+page.id+'/revisions/'+page.revision+'/cover/'+item.id;
}
