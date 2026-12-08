import fr from '../../translations/contents/fr';
import en from '../../translations/contents/en';
import { generatedTranslation } from '../../i18n/generated-translations';
import { ApiError } from '../../api/client';

export const kinds = ['page', 'section', 'faq', 'legal'] as const;
export const scopes = ['app', 'front'] as const;
export type Kind = typeof kinds[number];
export type Scope = typeof scopes[number];
export type ContentIdentity = { id: string; kind: Kind; content_key: string | null; titles?: Record<string,string> };
export function contentTitle(language:string|null,content:ContentIdentity):string {
  const locale=language?.toLowerCase().split(/[-_]/)[0]??'';
  return content.titles?.[locale] || content.content_key || content.id;
}
export type Definition = {key:string;kind:Kind;scopes:string[];labelKey:string;id:string|null};
export function definitionLabel(language:string|null,definition:Definition):string {return generatedTranslation(language,definition.labelKey)??definition.key;}
export type LocaleRow = { locale: string; slug: string; generation: number; draft_revision: number | null; published_revision: number | null };
export type Exposure = { visibility: 'hidden' | 'public'; generation: number; eligible: boolean };
export type Detail = ContentIdentity & { locales: LocaleRow[]; exposure: Record<Scope, Exposure> };
export type FaqItem = { question: string; answer: string };
export type Attachment = { id:string; originalName:string; mimeType:string; size:number; visibility:'private' };
export type Revision = { attachments: Attachment[]; faq_items: FaqItem[] | null; revision: number; title: string; body: string; seo_title: string; seo_description: string };
export type HistoryRow = { revision: number; title: string; created_at: string };
export type Language = { iso_code: string; name: string };

export function label(language: string | null, key: string): string {
  const base = language?.toLowerCase().split(/[-_]/)[0] === 'fr' ? fr : en;
  let value: unknown = base;
  for (const part of key.split('.')) value = typeof value === 'object' && value !== null ? (value as Record<string, unknown>)[part] : null;
  return generatedTranslation(language, 'bo.contents.' + key) ?? (typeof value === 'string' ? value : key);
}
export function errorKey(error: unknown): string {
  if (error instanceof ApiError) {
    const keys: Record<number, string> = {400:'invalid_request',401:'unauthorized',403:'forbidden',404:'not_found',409:'conflict'};
    return 'errors.' + (keys[error.status] ?? 'unavailable');
  }
  return 'errors.unavailable';
}
