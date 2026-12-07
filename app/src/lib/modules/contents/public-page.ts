import { api } from '../../api/client';
export type EditorialPage = { faq_items?: {question:string;answer:string}[] | null; id:string; kind:string; locale:string; slug:string; revision:number; title:string; body:string; seo_title:string; seo_description:string };
export async function fetchPage(locale:string,slug:string,signal:AbortSignal):Promise<EditorialPage>{
  if(!/^[a-z]{2,4}$/.test(locale)||slug.length>160||!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug)) throw new Error('Invalid content path');
  const path='/apiopen/contents/app/'+encodeURIComponent(locale)+'/pages/'+encodeURIComponent(slug);
  const {data}=await api<{data: EditorialPage}>(path, { public: true, signal, cache: 'no-store' });
  if(!data || data.locale!==locale || data.slug!==slug || typeof data.title!=='string' || typeof data.body!=='string' || typeof data.seo_title!=='string' || typeof data.seo_description!=='string') throw new Error('Invalid content response');
  return data;
}
