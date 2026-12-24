import { appApi, appApiBlob } from '../../api/session';
import { generatedTranslation } from '../../i18n/generated-translations';
import fr from '../../translations/contents/fr';
import en from '../../translations/contents/en';

export type AcceptanceSummary={content_id:string;locale:string;version_number:number;accepted_at:string;title:string};
export type AcceptanceMedia={id:string;originalName:string;mimeType:string;size:number;sha256:string;displayName?:string;alt?:string};
export type AcceptanceProof=Omit<AcceptanceSummary,'title'>&{snapshot_sha256:string;snapshot:{revision:number;published_at:string;title:string;body:string;kind:string;faq_items:{question:string;answer:string}[]|null;cover:AcceptanceMedia|null;attachments:AcceptanceMedia[]}};
export type AcceptancePage={items:AcceptanceSummary[];next:string|null};
export function acceptanceCopy(language:string,key:keyof typeof en):string {
  return generatedTranslation(language,'app.contents.'+key)??(language.toLowerCase().split(/[-_]/)[0]==='fr'?fr[key]:en[key]);
}
const base='/api/contents/acceptances';
function proofPath(row:AcceptanceSummary):string {
  if(!/^[a-f0-9]{32}$/.test(row.content_id)||! /^[a-z]{2,4}(?:-[a-z0-9]{2,8})*$/.test(row.locale)||row.locale.length>20||!Number.isSafeInteger(row.version_number)||row.version_number<1||row.version_number>2147483647)throw new Error('Invalid acceptance identity');
  return base+'/'+row.content_id+'/'+row.locale+'/'+row.version_number;
}
export async function listAcceptances(after:string|null=null,signal?:AbortSignal):Promise<AcceptancePage>{
  const {data}=await appApi<{data:AcceptancePage}>(base+(after?'?after='+encodeURIComponent(after):''),{cache:'no-store',signal});
  if(!data||!Array.isArray(data.items)||!(data.next===null||typeof data.next==='string'))throw new Error('Invalid acceptance response');
  return data;
}
export async function getAcceptance(row:AcceptanceSummary,signal?:AbortSignal):Promise<AcceptanceProof>{
  const {data}=await appApi<{data:AcceptanceProof}>(proofPath(row),{cache:'no-store',signal});
  if(!data||data.content_id!==row.content_id||data.locale!==row.locale||data.version_number!==row.version_number||!data.snapshot)throw new Error('Invalid acceptance response');
  return data;
}
export function acceptanceMedia(row:AcceptanceSummary,item:AcceptanceMedia,signal?:AbortSignal):Promise<Blob>{
  if(!/^[a-f0-9]{32}$/.test(item.id)||!Number.isSafeInteger(item.size)||item.size<0||item.size>10*1024*1024)throw new Error('Invalid acceptance media');
  return appApiBlob(proofPath(row)+'/media/'+item.id,{mimeType:item.mimeType,maxBytes:Math.max(1,item.size)},{signal});
}
