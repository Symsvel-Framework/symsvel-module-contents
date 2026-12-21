import fr from '../../translations/contents/fr';
import en from '../../translations/contents/en';
import { generatedTranslation } from '../../i18n/generated-translations';
import { ApiError } from '../../api/client';

export const kinds = ['page', 'section', 'faq', 'legal'] as const;
export const scopes = ['app', 'front'] as const;
export type Kind = typeof kinds[number];
export type Scope = typeof scopes[number];
export type ContentIdentity = { id: string; kind: Kind; content_key: string | null; titles?: Record<string,string> };
/** BO title only: identity is never a user-visible fallback. */
export function contentTitle(locale:string|null,content:ContentIdentity,language:string|null):string {
  const title=content.titles?.[locale?.toLowerCase()??''];
  return title?.trim()?title:content.content_key||label(language,'untitled');
}
export type Definition = {key:string;kind:Kind;scopes:string[];labelKey:string;id:string|null};
export function definitionLabel(language:string|null,definition:Definition):string {return generatedTranslation(language,definition.labelKey)??definition.key;}
export type LocaleRow = { locale: string; slug: string; generation: number; draft_revision: number | null; published_revision: number | null; official_version?: number | null; has_official_versions?: boolean };
export type Exposure = { visibility: 'hidden' | 'public'; generation: number; eligible: boolean };
export type StructureEntry = ContentIdentity & { parent_id:string|null; sort_order:number };
export type Structure = { generation:number; items:StructureEntry[]; next:string|null };
export type Detail = ContentIdentity & { parent_id:string|null; breadcrumbs:StructureEntry[]; structure_generation:number; child_counts?:{section:number;page:number}; revision?:boolean; revision_generation?:number; locales: LocaleRow[]; exposure: Record<Scope, Exposure> };
export type FaqItem = { question: string; answer: string };
export type Attachment = { id:string; originalName:string; mimeType:string; size:number; visibility:'private'; displayName?:string; alt?:string; canPurge?:boolean };
export type ImageMetadata = {id:string;name:string;alt:string};
export function mediaName(item:Attachment):string {return item.displayName??item.originalName;}
export function selectedImageMetadata(items:readonly (Attachment|null)[]):ImageMetadata[] {
  return items.filter((item):item is Attachment=>item!==null&&isCoverImage(item)&&(item.displayName!==undefined||item.alt!==undefined))
    .map(item=>({id:item.id,name:mediaName(item),alt:item.alt??''})).sort((a,b)=>a.id.localeCompare(b.id));
}
export function imageMetadataError(item:Attachment,name:string,alt:string,items:readonly (Attachment|null)[]):string|null {
  const clean=name.trim(),description=alt.trim();
  if(!clean||clean==='.'||clean==='..'||new TextEncoder().encode(name).length>255||new TextEncoder().encode(alt).length>2048
    ||Array.from(description).length>512||/[\p{Cc}]/u.test(name+alt)||/[\\/:*?"<>|]/.test(name))return 'imageMetadataInvalid';
  if(items.some(other=>other!==null&&other.id!==item.id&&isCoverImage(other)&&mediaName(other).trim().toLowerCase()===clean.toLowerCase()))return 'imageMetadataDuplicate';
  return null;
}
export const coverTypes = ['image/jpeg','image/png','image/gif','image/webp','image/avif'] as const;
export function isCoverImage(item: {mimeType:string}):boolean {return coverTypes.some(type=>type===item.mimeType);}
export type Revision = { cover?:Attachment|null; cover_id?:string|null; attachments: Attachment[]; faq_items: FaqItem[] | null; revision: number; title: string; body: string; seo_title: string; seo_description: string };
export type HistoryRow = { revision: number; title: string; created_at: string };
export type OfficialVersion = { version_number: number; revision: number; published_at: string };
export type Language = { iso_code: string; name: string; primary:boolean; active:boolean; pre_open:boolean };
export type EditorialContext = { languages:Language[]; multilingual:boolean; canEdit:boolean; canPublish:boolean; managedImages?:boolean; canEditSource?:boolean };
export function editingLanguage(context:EditorialContext, candidate:string|null, ui:string|null):string {
  const primary=context.languages.find(row=>row.primary)?.iso_code??'';
  if(!context.multilingual)return primary;
  return [candidate,ui,primary].find(code=>context.languages.some(row=>row.iso_code===code))??'';
}
export function insertionBefore(items:readonly StructureEntry[],source:string,target:string,after:boolean,next:string|null):string|null|undefined {
  const rows=items.filter(row=>row.id!==source);
  const index=rows.findIndex(row=>row.id===target);
  if(source===target||index<0||!items.some(row=>row.id===source))return undefined;
  if(!after)return target;
  // Do not mistake the end of a loaded page for the end of the collection.
  if(index+1===rows.length&&next!==null)return undefined;
  return rows[index+1]?.id??null;
}

export function label(language: string | null, key: string): string {
  const catalogues:Record<string,unknown>={fr,en};
  const lookup=(base:unknown)=>{
    let value=base;
    for(const part of key.split('.'))value=typeof value==='object'&&value!==null?(value as Record<string,unknown>)[part]:null;
    return typeof value==='string'?value:null;
  };
  return generatedTranslation(language,'bo.contents.'+key)??lookup(catalogues[language?.toLowerCase().split(/[-_]/)[0]??''])??lookup(en)??key;
}
/** User-facing publication state, without technical revision identifiers. */
export function publicationStatus(language: string | null, row: LocaleRow, versioned: boolean): string {
  const parts = [label(language, row.published_revision === null ? 'notPublished' : 'published')];
  if (versioned && row.published_revision !== null) {
    parts.push(row.official_version == null ? label(language, 'noOfficialVersion') : `${label(language, 'officialVersion')} ${row.official_version}`);
  }
  if (row.draft_revision !== null) parts.push(label(language, 'draft'));
  return parts.join(' · ');
}

export function errorKey(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.code === 'image_processing_busy') return 'imageBusy';
    if (error.code === 'committed_write_incomplete') return 'errors.committed_write_incomplete';
    const keys: Record<number, string> = {400:'invalid_request',401:'unauthorized',403:'forbidden',404:'not_found',409:'conflict'};
    return 'errors.' + (keys[error.status] ?? 'unavailable');
  }
  return 'errors.unavailable';
}

/** Reorder only members of the selected list, leaving other MIME groups in place. */
export function reorderAttachments(items:readonly Attachment[],source:string,target:string,after:boolean):Attachment[] {
  const item=items.find(row=>row.id===source),destination=items.find(row=>row.id===target);
  if(!item||!destination||source===target||isCoverImage(item)!==isCoverImage(destination))return [...items];
  const image=isCoverImage(item);
  const group=items.filter(row=>isCoverImage(row)===image&&row.id!==source);
  const index=group.findIndex(row=>row.id===target);
  group.splice(index+(after?1:0),0,item);
  let next=0;
  return items.map(row=>isCoverImage(row)===image?group[next++]:row);
}

export type DeletionPlan={generation:number;sections:number;articles:number};
export type TrashEntry=ContentIdentity&{batch_id:string;deleted_at:string};
export type TrashPage={generation:number;items:TrashEntry[];next:string|null};

/** Recover metadata only for the explicitly selected revision cover. Never guess from gallery order. */
export function revisionMedia(revision:Revision,inventory:readonly Attachment[]=[]):{coverId:string|null;cover:Attachment|null;attachments:Attachment[]} {
  const coverId=revision.cover_id===undefined?(revision.cover?.id??null):revision.cover_id;
  const cover=coverId===null?null:([revision.cover,...revision.attachments,...inventory].find(item=>item?.id===coverId&&isCoverImage(item))??null);
  return {coverId,cover,attachments:revision.attachments.filter(item=>item.id!==coverId)};
}
