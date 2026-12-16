import { api, apiBaseUrl } from '../../api/client';
export type ImageSlot = 'thumbnail'|'list'|'cover'|'modal';
export type PublicAttachment = {id:string;originalName:string;mimeType:string;size:number;visibility:'private';displayName?:string;alt?:string;variants?:Partial<Record<ImageSlot,string>>};
export type PublicLink = {id:string;kind:'section'|'page';title:string;slug:string};
export type ChildPage = {items:PublicLink[];next:number|null};
export type PublicNavigation = {parent:PublicLink|null;sections:ChildPage|null;articles:ChildPage|null};
export type EditorialPage = { navigation?:PublicNavigation; cover?: PublicAttachment|null; attachments?: PublicAttachment[]; faq_items?: {question:string;answer:string}[] | null; id:string; kind:string; locale:string; slug:string; revision:number; versioning?:boolean; official_version?:number|null; title:string; body:string; seo_title:string; seo_description:string };
export async function fetchPage(locale:string,slug:string,signal:AbortSignal):Promise<EditorialPage>{
  if(!/^[a-z]{2,4}$/.test(locale)||slug.length>160||!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug)) throw new Error('Invalid content path');
  const path='/apiopen/contents/app/'+encodeURIComponent(locale)+'/pages/'+encodeURIComponent(slug);
  const {data}=await api<{data: EditorialPage}>(path, { public: true, signal, cache: 'no-store' });
  if(!data || data.locale!==locale || data.slug!==slug || typeof data.title!=='string' || typeof data.body!=='string' || typeof data.seo_title!=='string' || typeof data.seo_description!=='string') throw new Error('Invalid content response');
  return data;
}

/** Managed variants never fall back to a raw private original. */
export function variantUrl(item:PublicAttachment,slot:ImageSlot):string|null {
  const value=item.variants?.[slot];
  if(typeof value!=='string')return null;
  try{
    const url=new URL(value);
    if(!['http:','https:'].includes(url.protocol)||url.username||url.password||url.search||url.hash
      ||! /\/image-projections\/[a-f0-9]{32}\.(jpeg|png|webp|avif)$/.test(url.pathname))return null;
    return url.href;
  }catch{return null;}
}

/** A navigation download, not a credentialed public binary fetch. */
export function attachmentUrl(page:EditorialPage,item:PublicAttachment):string|null {
  if(!/^[a-f0-9]{32}$/.test(page.id)||!/^[a-f0-9]{32}$/.test(item.id)||!/^[a-z]{2,4}$/.test(page.locale)||!Number.isSafeInteger(page.revision)||page.revision<1)return null;
  if(item.variants!==undefined)return variantUrl(item,'modal');
  return apiBaseUrl()+'/apiopen/contents/app/'+page.locale+'/id/'+page.id+'/revisions/'+page.revision+'/documents/'+item.id;
}

/** Only a published revision's explicit raster cover can be embedded. */
export function coverUrl(page:EditorialPage):string|null {
  const item=page.cover;
  if(!item||!['image/jpeg','image/png','image/gif','image/webp','image/avif'].includes(item.mimeType))return null;
  if(!/^[a-f0-9]{32}$/.test(page.id)||!/^[a-f0-9]{32}$/.test(item.id)||!/^[a-z]{2,4}$/.test(page.locale)||!Number.isSafeInteger(page.revision)||page.revision<1)return null;
  if(item.variants!==undefined)return variantUrl(item,'cover');
  return apiBaseUrl()+'/apiopen/contents/app/'+page.locale+'/id/'+page.id+'/revisions/'+page.revision+'/cover/'+item.id;
}

export function editorialHref(locale:string,item:PublicLink):string|null {
  if(!/^[a-z]{2,4}$/.test(locale)||typeof item.slug!=='string'||item.slug.length>160||!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(item.slug))return null;
  return '/pages/'+locale+'/'+item.slug;
}
export async function fetchChildren(locale:string,id:string,kind:'section'|'page',offset:number,signal:AbortSignal):Promise<ChildPage>{
  if(!/^[a-z]{2,4}$/.test(locale)||!/^[a-f0-9]{32}$/.test(id)||!['section','page'].includes(kind)||!Number.isSafeInteger(offset)||offset<0||offset>2147483597)throw new Error('Invalid collection path');
  const path='/apiopen/contents/app/'+locale+'/id/'+id+'/children/'+kind+'?offset='+offset;
  const {data}=await api<{data:ChildPage}>(path,{public:true,signal,cache:'no-store'});
  if(!data||!Array.isArray(data.items)||!(data.next===null||(Number.isSafeInteger(data.next)&&data.next>offset)))throw new Error('Invalid collection response');
  return data;
}
