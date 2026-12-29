import { describe, it, expect } from 'vitest';
import {revisionMedia,contentTitle,editingLanguage,insertionBefore,isCoverImage,coverTypes,reorderAttachments,label,publicationStatus,type Attachment,type StructureEntry,type EditorialContext} from './presentation';

describe('editorial collection and language context',()=>{
  it('formats the publication status without technical revision numbers',()=>{
    const row={locale:'en',slug:'terms',generation:8,published_revision:5,draft_revision:null,official_version:1};
    expect(publicationStatus('en',row,true)).toBe('Published · Version 1');
    expect(publicationStatus('fr',row,true)).toBe('Publié · Version 1');
    expect(publicationStatus('xx',row,true)).toBe('Published · Version 1');
    expect(publicationStatus('en',row,false)).toBe('Published');
    expect(publicationStatus('en',{...row,draft_revision:7},true)).toBe('Published · Version 1 · Draft');
    expect(publicationStatus('en',{...row,published_revision:null,official_version:null,draft_revision:7},true)).toBe('Not published · Draft');
    expect(publicationStatus('en',{...row,official_version:null},true)).toBe('Published · No official version yet');
  });
  it('uses the direct publication wording in French, English and the English fallback',()=>{
    expect(label('fr','publish')).toBe('Publier');
    expect(label('en','publish')).toBe('Publish');
    expect(label('xx','publish')).toBe('Publish');
    expect(label('fr','unsaved')).toBe('Vous avez des modifications non enregistrées.');
    expect(label('en','unsaved')).toBe('You have unsaved changes.');
    expect(label('xx','unsaved')).toBe('You have unsaved changes.');
    expect(label('fr','revisionMode')).toBe('Versionnement');
    expect(label('en','revisionMode')).toBe('Versioning');
    expect(label('xx','revisionMode')).toBe('Versioning');
    for(const [key,french,english] of [['attachedImages','Galerie','Gallery'],['attachedDocuments','Documents joints','Attached documents']]){
      expect(label('fr',key)).toBe(french);
      expect(label('en',key)).toBe(english);
      expect(label('xx',key)).toBe(english);
    }
    for(const key of ['disableRevisionTitle','disableRevisionHint','confirmDisableRevision','officialVersion','noOfficialVersion']){
      expect(label('fr',key)).not.toBe(key);expect(label('en',key)).not.toBe(key);expect(label('xx',key)).toBe(label('en',key));
    }
  });
  const context:EditorialContext={multilingual:false,canEdit:true,canPublish:true,languages:[{iso_code:'de',name:'Deutsch',primary:true,active:true,pre_open:false},{iso_code:'fr',name:'Français',primary:false,active:false,pre_open:true}]};
  it('uses the configured primary in monolingual mode without a hardcoded editorial fallback',()=>{
    expect(editingLanguage(context,'fr','fr')).toBe('de');
    expect(editingLanguage({...context,multilingual:true},'fr','de')).toBe('fr');
    expect(editingLanguage({...context,multilingual:true},'xx','xx')).toBe('de');
    expect(editingLanguage({...context,languages:[]},'fr','fr')).toBe('');
  });
  it('uses localized labels instead of technical identities when a translation is missing',()=>{
    const page={id:'a'.repeat(32),kind:'page' as const,content_key:null,titles:{fr:'Titre'}};
    expect(contentTitle('fr',page,'en')).toBe('Titre');
    expect(contentTitle('en',page,'fr')).toBe('Sans titre dans cette langue');
    expect(contentTitle('en',page,'de')).toBe('Untitled in this language');
    expect(contentTitle('en',{...page,titles:{en:'  '}},'en')).toBe('Untitled in this language');
    expect(contentTitle('en',{...page,content_key:'project.legal'},'en')).toBe('project.legal');
  });
  it('maps stable row drops to sibling anchors and refuses a partial-page end',()=>{
    const items:StructureEntry[]=['a','b','c'].map((id,sort_order)=>({id,sort_order,kind:'page',content_key:null,parent_id:null}));
    expect(insertionBefore(items,'a','b',true,null)).toBe('c');
    expect(insertionBefore(items,'c','a',false,null)).toBe('a');
    expect(insertionBefore(items,'a','c',true,null)).toBeNull();
    expect(insertionBefore(items,'a','c',true,'c')).toBeUndefined();
    expect(insertionBefore(items,'a','a',true,null)).toBeUndefined();
  });
});

import { render } from 'vitest-browser-svelte';
import EditorialCollection from './EditorialCollection.svelte';
import { vi } from 'vitest';

describe('rendered editorial collection',()=>{
  const items:StructureEntry[]=[{id:'a',kind:'section',content_key:null,parent_id:null,sort_order:0,titles:{de:'Erste',fr:'Autre'}},{id:'b',kind:'section',content_key:null,parent_id:null,sort_order:1,titles:{de:'Zweite'}}];
  const props={collection:{generation:9,items,next:null},kind:'section' as const,parent:null,language:'en',locale:'de',busy:false,canEdit:true,onOpen:vi.fn(),onCreate:vi.fn(),onRefresh:vi.fn(),onMore:vi.fn(),onMove:vi.fn()};
  it('shows exact editorial titles and submits the selected sibling anchor',async()=>{
    const onMove=vi.fn();
    const screen=render(EditorialCollection,{...props,onMove});
    await expect.element(screen.getByText('Erste',{exact:true})).toBeVisible();
    expect(screen.getByText('Autre',{exact:true}).query()).toBeNull();
    await screen.getByRole('button',{name:'Move : Zweite'}).click();
    await screen.getByRole('button',{name:'Insert before'}).click();
    expect(onMove).toHaveBeenCalledExactlyOnceWith('b','a',9);
  });
  it('does not expose a full or shortened technical identity for missing translations',async()=>{
    const id='1234567890abcdef1234567890abcdef';
    const onOpen=vi.fn();
    const screen=render(EditorialCollection,{...props,onOpen,collection:{generation:9,items:[{...items[0],id,titles:{fr:'Autre'}}],next:null}});
    await expect.element(screen.getByText('Untitled in this language',{exact:true})).toBeVisible();
    expect(document.body.textContent).not.toContain(id.slice(0,8));
    await screen.getByRole('button',{name:'Open',exact:true}).click();
    expect(onOpen).toHaveBeenCalledExactlyOnceWith(id);
  });
  it('disables structural mutation for read-only access',async()=>{
    const screen=render(EditorialCollection,{...props,canEdit:false});
    await expect.element(screen.getByRole('button',{name:'Create section'})).toBeDisabled();
    await expect.element(screen.getByRole('button',{name:'Move : Erste'})).toBeDisabled();
    await expect.element(screen.getByRole('button',{name:'Open'}).first()).toBeEnabled();
  });
});

import EditorialDestination from './EditorialDestination.svelte';
import {boApi,boApiBlob} from '../../api/session';
vi.mock('../../api/session',()=>({boApi:vi.fn(),boApiBlob:vi.fn()}));

describe('rendered editorial destination',()=>{
  const row=(id:string,title:string,parent_id:string|null=null):StructureEntry=>({id,kind:'section',content_key:null,parent_id,sort_order:0,titles:{de:title}});
  const props={source:'source',sourceParent:null,generation:12,language:'en',locale:'de',busy:false,onMove:vi.fn(),onCancel:vi.fn()};
  it('excludes the source branch, navigates into a section and moves with the observed generation',async()=>{
    const api=vi.mocked(boApi);
    api.mockReset();
    api.mockResolvedValueOnce({data:{generation:12,items:[row('source','Quelle'),row('target','Ziel')],next:null}});
    api.mockResolvedValueOnce({data:{generation:12,items:[row('child','Kind','target')],next:null}});
    const onMove=vi.fn();
    const screen=render(EditorialDestination,{...props,onMove});
    await expect.element(screen.getByText('Ziel',{exact:true})).toBeVisible();
    expect(screen.getByText('Quelle',{exact:true}).query()).toBeNull();
    await expect.element(screen.getByRole('button',{name:'Move here'})).toBeDisabled();
    await screen.getByRole('button',{name:'Open'}).click();
    await expect.element(screen.getByText('Kind',{exact:true})).toBeVisible();
    expect(api.mock.calls[1][0]).toContain('parent_id=target');
    await screen.getByRole('button',{name:'Move here'}).click();
    expect(onMove).toHaveBeenCalledExactlyOnceWith('target',12);
  });
  it('refuses a stale destination snapshot',async()=>{
    const api=vi.mocked(boApi);api.mockReset();
    api.mockResolvedValueOnce({data:{generation:13,items:[row('target','Ziel')],next:null}});
    const onMove=vi.fn();
    const screen=render(EditorialDestination,{...props,sourceParent:'old',onMove});
    await expect.element(screen.getByText('Content has changed or a value already exists.')).toBeVisible();
    await expect.element(screen.getByRole('button',{name:'Move here'})).toBeDisabled();
    expect(onMove).not.toHaveBeenCalled();
  });
  it('can return a nested article or section to root',async()=>{
    const api=vi.mocked(boApi);api.mockReset();
    api.mockResolvedValueOnce({data:{generation:12,items:[],next:null}});
    const onMove=vi.fn();
    const screen=render(EditorialDestination,{...props,sourceParent:'old',onMove});
    await expect.element(screen.getByRole('button',{name:'Move here'})).toBeEnabled();
    await screen.getByRole('button',{name:'Move here'}).click();
    expect(onMove).toHaveBeenCalledExactlyOnceWith(null,12);
  });
});

 describe('cover selection',()=>{
  it('accepts only the five supported raster MIME types, never SVG or PDF',()=>{
    for(const mimeType of coverTypes)expect(isCoverImage({mimeType})).toBe(true);
    for(const mimeType of ['image/svg+xml','application/pdf','text/plain','image/png; charset=utf-8',''])expect(isCoverImage({mimeType})).toBe(false);
  });
 });

import ContentsPage from './routes/contents/+page.svelte';
import '../../../app.css';
import {setUiLanguage,setTranslationLanguage} from '../../api/locales';
import {afterEach} from 'vitest';
afterEach(()=>{setUiLanguage(null);setTranslationLanguage(null);});

describe('stored cover normalization',()=>{
  const image:Attachment={id:'a'.repeat(32),originalName:'cover.png',mimeType:'image/png',size:10,visibility:'private'};
  const other:Attachment={...image,id:'b'.repeat(32),originalName:'other.png'};
  const base={revision:1,title:'Article',body:'',seo_title:'',seo_description:'',faq_items:null,attachments:[image,other]};
  it('uses the saved cover ID even if the historical attachment list duplicated it',()=>{
    expect(revisionMedia({...base,cover_id:image.id,cover:null})).toEqual({coverId:image.id,cover:image,attachments:[other]});
  });
  it('resolves a missing cover only by its explicit ID in the private inventory',()=>{
    expect(revisionMedia({...base,cover_id:image.id,cover:null,attachments:[other]},[image])).toEqual({coverId:image.id,cover:image,attachments:[other]});
    expect(revisionMedia({...base,cover_id:null,cover:null},[image])).toEqual({coverId:null,cover:null,attachments:[image,other]});
  });
});

describe('actual BO cover form',()=>{
  it('localizes managed imports and falls back to English',()=>{
    for(const key of ['imageImport','imageWarning','imageWarningHint','imageContinue','slot_thumbnail','slot_list','slot_cover','slot_modal','imageBusy','documentTypeHint']){
      expect(label('en',key)).not.toBe(key);
      expect(label('fr',key)).not.toBe(key);
      expect(label('fr',key)).not.toBe(label('en',key));
      expect(label('xx',key)).toBe(label('en',key));
    }
  });
  it.each(['section','page','faq'] as const)('selects and removes a raster cover on %s independently of attachments and saves the reference',async(kind)=>{
    setUiLanguage('en');
    const png=Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='),char=>char.charCodeAt(0));
    const blob=new Blob([png],{type:'image/png'});
    const id='a'.repeat(32),image={id:'b'.repeat(32),originalName:'cover.png',mimeType:'image/png',size:blob.size,visibility:'private'};
    const previewApi=vi.mocked(boApiBlob);
    previewApi.mockReset();
    previewApi.mockResolvedValue(blob);
    const pdf={id:'c'.repeat(32),originalName:'manual.pdf',mimeType:'application/pdf',size:128,visibility:'private'};
    const identity={id,kind,content_key:null,parent_id:null,sort_order:0,titles:{en:'Section A'}};
    const second={...image,id:'d'.repeat(32),originalName:'second.png'};
    const trial={...image,id:'e'.repeat(32),originalName:'trial.png',canPurge:true};
    const uploaded={...image,id:'f'.repeat(32),originalName:'small.png'};
    const root='/apibo/contents/'+id+'/en/images';
    const intent='1'.repeat(32);
    const pending=root+'/'+uploaded.id+'/gallery/'+intent;
    let trialDeleted=false;
    let cover_id:string|null=null;
    let gallery=[image,second];
    let metadata:Array<{id:string;name:string;alt:string}>=[];
    const present=(row:typeof image)=>{const entry=metadata.find(item=>item.id===row.id);return entry?{...row,displayName:entry.name,alt:entry.alt}:row;};
    let generation=1;
    let publishedRevision:number|null=null;
    let title='Section A';
    const api=vi.mocked(boApi);
    api.mockReset();
    api.mockImplementation(async (path,init)=>{
      if(path===root+'/gallery'){
        expect(init?.method).toBe('POST');
        expect((init?.body as FormData).get('file')).toBeInstanceOf(File);
        return {data:{status:'confirmation_required',usage:'gallery',uploadId:uploaded.id,confirmationId:intent,width:320,height:200,insufficient:['modal']}};
      }
      if(path===pending&&init?.method==='DELETE')return {data:{status:'cancelled'}};
      if(path===pending+'/confirm'){
        expect(init?.method).toBe('POST');
        expect(JSON.parse(String(init?.body))).toEqual({confirmed:true});
        return {data:{status:'ready',usage:'gallery',document:uploaded}};
      }
      if(path.startsWith(root+'/')){
        const document=[image,second].find(row=>path.startsWith(root+'/'+row.id+'/'));
        expect(document).toBeDefined();
        expect(init?.method).toBe('POST');
        expect(init?.body).toBeUndefined();
        return {data:{status:'ready',usage:path.split('/').pop(),document}};
      }
      if(path==='/apibo/contents/context')return {data:{managedImages:kind==='page',languages:[{iso_code:'en',name:'English',primary:true,active:true,pre_open:false}],multilingual:false,canEdit:true,canPublish:true}};
      if(path.startsWith('/apibo/contents/structure?'))return {data:{generation:1,items:[identity],next:null}};
      if(path==='/apibo/contents/'+id)return {data:{...identity,breadcrumbs:[],structure_generation:1,child_counts:{section:3,page:12},locales:[{locale:'en',slug:'section-a',generation,draft_revision:publishedRevision===null?generation:null,published_revision:publishedRevision}],exposure:{app:{visibility:'hidden',generation:0,eligible:true},front:{visibility:'hidden',generation:0,eligible:true}}}};
      if(path.includes('/revisions/'))return {data:{revision:publishedRevision??generation,title,body:'<p>Text</p>',seo_title:'',seo_description:'',faq_items:kind==='faq'?[{question:'Question?',answer:'Answer.'}]:null,attachments:gallery.map(present),cover_id,cover:cover_id===image.id?present(image):cover_id===second.id?present(second):null}};
      if(path.endsWith('/history'))return {data:[]};
      if(path.endsWith('/documents'))return {data:[{...image,canPurge:false},{...second,canPurge:false},pdf,...(trialDeleted?[]:[trial])]};
      if(path.endsWith('/documents/'+trial.id)&&init?.method==='DELETE'){trialDeleted=true;return {data:{deleted:true}};}
      if((path.endsWith('/publish-draft')||path.endsWith('/publish-faq-draft'))&&init?.method==='PUT'){
        const body=JSON.parse(String(init.body));
        expect(body.generation).toBe(generation);
        title=body.title;
        publishedRevision=generation+1;generation+=2;
        return {data:{generation,draft_revision:null,published_revision:publishedRevision}};
      }
      if((path.endsWith('/draft')||path.endsWith('/faq-draft'))&&init?.method==='PUT'){
        const body=JSON.parse(String(init.body));
        cover_id=body.cover_id;gallery=body.attachments.map((upload:string)=>[image,second].find(row=>row.id===upload)!);metadata=body.image_metadata??metadata;generation++;
        return {data:{generation,draft_revision:generation}};
      }
      throw new Error('Unexpected request: '+path);
    });
    const screen=render(ContentsPage);
    if(kind==='page')await screen.getByRole('button',{name:'Standalone articles',exact:true}).click();
    if(kind==='faq')await screen.getByRole('button',{name:'FAQ',exact:true}).click();
    await screen.getByRole('button',{name:'Open',exact:true}).click();
    if(kind==='section'){
      await expect.element(screen.getByRole('button',{name:'Subsections 3',exact:true})).toBeVisible();
      await expect.element(screen.getByRole('button',{name:'Articles 12',exact:true})).toBeVisible();
    }
    if(kind!=='faq'){
      const location=screen.getByRole('region',{name:'Editorial location'});
      await expect.element(location.getByRole('button',{name:'Move to another section'})).toBeVisible();
      expect(document.querySelector('.form-sidebar')?.contains(document.querySelector('[aria-label="Editorial location"]'))).toBe(true);
    }
    expect(screen.getByText('Saved revision preview',{exact:true}).query()).toBeNull();
    const region=screen.getByRole('region',{name:'Cover image'});
    await expect.element(region.getByText('No cover.',{exact:true})).toBeVisible();
    expect(region.getByRole('img',{name:'cover.png'}).query()).toBeNull();
    expect(document.querySelector('.form-sidebar > .cover-field')).not.toBeNull();
    await expect.element(region.getByRole('combobox',{name:'Choose cover image',exact:true})).toBeEnabled();
    expect(region.getByRole('button',{name:'Select',exact:true}).query()).toBeNull();
    expect(region.getByRole('button',{name:'Upload',exact:true}).query()).toBeNull();
    const images=screen.getByRole('region',{name:'Gallery',exact:true});
    await expect.element(images).toBeVisible();
    expect(screen.getByText('No documents.',{exact:true}).query()).toBeNull();
    expect(screen.getByText('Revision images',{exact:true}).query()).toBeNull();
    await screen.getByText('Unused images (1)',{exact:true}).click();
    const initialUnused=screen.getByRole('region',{name:'Unused images',exact:true});
    await initialUnused.getByRole('group',{name:'trial.png',exact:true}).getByRole('button',{name:'Delete permanently',exact:true}).click();
    const purge=screen.getByRole('dialog',{name:'Delete permanently',exact:true});
    await expect.element(purge).toBeVisible();
    await purge.getByRole('button',{name:'Cancel',exact:true}).click();
    await expect.poll(()=>purge.query()).toBeNull();
    expect(trialDeleted).toBe(false);
    await initialUnused.getByRole('group',{name:'trial.png',exact:true}).getByRole('button',{name:'Delete permanently',exact:true}).click();
    await purge.getByRole('button',{name:'Confirm deletion',exact:true}).click();
    await expect.poll(()=>trialDeleted).toBe(true);
    await expect.poll(()=>purge.query()).toBeNull();
    expect(api.mock.calls.filter(([,init])=>init?.method==='DELETE')).toHaveLength(1);
    const card=images.getByRole('group',{name:'cover.png',exact:true});
    await expect.element(card).toBeVisible();
    // Native Documents thumbnails are lazy: scroll the card into the viewport before waiting for its image.
    card.element().scrollIntoView({block:'center',inline:'nearest'});
    const thumbnail=card.getByRole('img',{name:'cover.png',exact:true});
    await expect.element(thumbnail).toBeVisible();
    await thumbnail.click();
    const modal=screen.getByRole('dialog',{name:'View document',exact:true});
    await expect.element(modal).toBeVisible();
    await expect.element(modal.getByRole('img',{name:'cover.png',exact:true})).toBeVisible();
    await modal.getByRole('button',{name:'Close',exact:true}).click();
    await expect.poll(()=>modal.query()).toBeNull();
    await expect.poll(()=>document.querySelector('dialog[open]')).toBeNull();
    await region.getByRole('combobox',{name:'Choose cover image',exact:true}).selectOptions(image.id);
    await expect.element(region.getByRole('button',{name:'Remove cover'})).toBeEnabled();
    await expect.element(region.getByRole('img',{name:'cover.png'}).first()).toBeVisible();
    await expect.poll(()=>document.querySelector<HTMLImageElement>('.cover-preview img')?.naturalWidth).toBe(1);
    await region.getByRole('img',{name:'cover.png',exact:true}).click();
    await expect.element(modal).toBeVisible();
    await modal.getByRole('button',{name:'Close',exact:true}).click();
    await expect.poll(()=>modal.query()).toBeNull();
    await expect.poll(()=>document.querySelector('dialog[open]')).toBeNull();
    expect(previewApi.mock.calls.some(([path])=>path===`/apibo/contents/${id}/en/documents/${image.id}/preview`)).toBe(true);
    expect(images.getByText('cover.png',{exact:true}).query()).toBeNull();
    expect(screen.getByRole('region',{name:'Images',exact:true}).getByText('cover.png',{exact:true}).query()).toBeNull();
    await images.getByRole('group',{name:'second.png',exact:true}).getByRole('button',{name:'Select as cover',exact:true}).click();
    await expect.element(region.getByRole('img',{name:'second.png'})).toBeVisible();
    await expect.element(images.getByRole('group',{name:'cover.png',exact:true})).toBeVisible();
    expect(images.getByRole('group',{name:'second.png',exact:true}).query()).toBeNull();
    await images.getByRole('group',{name:'cover.png',exact:true}).getByRole('button',{name:'Select as cover',exact:true}).click();
    // The same editor applies to the cover and gallery. A collision never changes the draft.
    await region.getByRole('button',{name:'Edit image',exact:true}).click();
    const editor=screen.getByRole('dialog',{name:'Edit image',exact:true});
    await editor.getByRole('textbox',{name:'Display name',exact:true}).fill('SECOND.PNG');
    await editor.getByRole('button',{name:'Apply',exact:true}).click();
    await expect.element(editor.getByText('This name is already used by an image in this content.')).toBeVisible();
    await editor.getByRole('textbox',{name:'Display name',exact:true}).fill('Illustration.png');
    await editor.getByRole('textbox',{name:'Alternative text',exact:true}).fill('Cover description');
    await editor.getByRole('button',{name:'Apply',exact:true}).click();
    await expect.poll(()=>editor.query()).toBeNull();
    await expect.element(region.getByText('Illustration.png',{exact:true})).toBeVisible();
    await images.getByRole('group',{name:'second.png',exact:true}).getByRole('button',{name:'Edit image',exact:true}).click();
    await editor.getByRole('textbox',{name:'Display name',exact:true}).fill('Gallery.png');
    await editor.getByRole('textbox',{name:'Alternative text',exact:true}).fill('Gallery description');
    await editor.getByRole('button',{name:'Apply',exact:true}).click();
    await expect.poll(()=>editor.query()).toBeNull();
    await expect.element(images.getByRole('group',{name:'Gallery.png',exact:true})).toBeVisible();
    if(kind!=='page')await screen.getByText('Attachments',{exact:true}).click();
    expect(screen.getByText('No attachments.',{exact:true}).query()).toBeNull();
    await expect.element(screen.getByText('manual.pdf',{exact:true})).toBeVisible();
    await screen.getByRole('button',{name:'Save draft'}).click();
    await expect.element(screen.getByRole('button',{name:'Save draft'})).toBeDisabled();
    expect(cover_id).toBe(image.id);
    await expect.element(region.getByRole('img',{name:'cover.png'}).first()).toBeVisible();
    const saved=api.mock.calls.find(([path,init])=>path.endsWith(kind==='faq'?'/faq-draft':'/draft')&&init?.method==='PUT');
    expect(JSON.parse(String(saved?.[1]?.body)).attachments).toEqual([second.id]);
    expect(JSON.parse(String(saved?.[1]?.body)).image_metadata).toEqual([{id:image.id,name:'Illustration.png',alt:'Cover description'},{id:second.id,name:'Gallery.png',alt:'Gallery description'}]);
    await expect.element(region.getByText('Cover description',{exact:true})).toBeVisible();
    await region.getByRole('button',{name:'Remove cover'}).click();
    await expect.poll(()=>document.querySelector('.cover-preview img')).toBeNull();
    await screen.getByText('Unused images (1)',{exact:true}).click();
    const unused=screen.getByRole('region',{name:'Unused images',exact:true});
    await expect.element(unused.getByRole('group',{name:'cover.png',exact:true})).toBeVisible();
    await expect.element(unused.getByText('Unused',{exact:true})).toBeVisible();
    await expect.element(unused.getByRole('button',{name:'Add to gallery',exact:true})).toBeEnabled();
    expect(unused.getByRole('button',{name:'Edit image',exact:true}).query()).toBeNull();
    expect(unused.getByRole('button',{name:'Delete permanently',exact:true}).query()).toBeNull();
    await expect.element(unused.getByText('Retained in a saved revision.',{exact:true})).toBeVisible();
    expect(images.getByRole('group',{name:'cover.png',exact:true}).query()).toBeNull();
    await screen.getByRole('button',{name:'Save draft'}).click();
    await expect.element(screen.getByRole('button',{name:'Save draft'})).toBeDisabled();
    expect(cover_id).toBeNull();
    await region.getByRole('combobox',{name:'Choose cover image',exact:true}).selectOptions(image.id);
    await expect.element(region.getByRole('img',{name:'cover.png',exact:true})).toBeVisible();
    await region.getByRole('button',{name:'Remove cover'}).click();
    await screen.getByRole('textbox',{name:'Title',exact:true}).fill('Updated section');
    await expect.element(screen.getByRole('button',{name:'Publish',exact:true})).toBeEnabled();
    await screen.getByRole('button',{name:'Publish',exact:true}).click();
    await expect.element(screen.getByRole('button',{name:'Save draft'})).toBeDisabled();
    expect(publishedRevision).not.toBeNull();
    const direct=api.mock.calls.filter(([path,init])=>path.endsWith(kind==='faq'?'/publish-faq-draft':'/publish-draft')&&init?.method==='PUT');
    expect(direct).toHaveLength(1);
    expect(JSON.parse(String(direct[0][1]?.body)).title).toBe('Updated section');
    expect(api.mock.calls.filter(([path,init])=>path.endsWith(kind==='faq'?'/faq-draft':'/draft')&&init?.method==='PUT')).toHaveLength(2);
    expect(api.mock.calls.some(([path])=>path.endsWith('/publish'))).toBe(false);
    if(kind==='page'){
      expect(api.mock.calls.some(([path])=>path===root+'/'+image.id+'/cover')).toBe(true);
      expect(api.mock.calls.some(([path])=>path===root+'/'+image.id+'/gallery')).toBe(true);
      const input=document.querySelector<HTMLInputElement>('input[type="file"][accept*="image/png"]')!;
      const choose=()=>{
        const transfer=new DataTransfer();
        transfer.items.add(new File([blob],'small.png',{type:'image/png'}));
        input.files=transfer.files;
        input.dispatchEvent(new Event('change',{bubbles:true}));
      };
      const prompt=screen.getByRole('dialog',{name:'Image too small'});
      choose();
      await expect.element(prompt.getByText('Enlarged view')).toBeVisible();
      await prompt.getByRole('button',{name:'Cancel',exact:true}).click();
      await expect.poll(()=>api.mock.calls.some(([path,init])=>path===pending&&init?.method==='DELETE')).toBe(true);
      await expect.poll(()=>input.disabled).toBe(false);
      expect(images.getByRole('group',{name:'small.png'}).query()).toBeNull();
      choose();
      await prompt.getByRole('button',{name:'Continue',exact:true}).click();
      await expect.element(images.getByRole('group',{name:'small.png',exact:true})).toBeVisible();
      expect(api.mock.calls.filter(([path])=>path===pending+'/confirm')).toHaveLength(1);
      expect(api.mock.calls.some(([path,init])=>path.endsWith('/documents')&&init?.method==='POST')).toBe(false);
    }else{
      expect(api.mock.calls.some(([path])=>path.startsWith(root+'/'))).toBe(false);
    }
  });
});


describe('editor source capability',()=>{
  it.each([true,false,undefined])('exposes source only for an explicit server capability (%s)',async(canEditSource)=>{
    setUiLanguage('en');setTranslationLanguage('en');
    const api=vi.mocked(boApi);api.mockReset();
    api.mockImplementation(async(path)=>{
      if(path==='/apibo/contents/context')return {data:{languages:[{iso_code:'en',name:'English',primary:true,active:true,pre_open:false}],multilingual:false,canEdit:true,canPublish:true,canEditSource}};
      if(path.startsWith('/apibo/contents/structure?'))return {data:{generation:0,items:[],next:null}};
      throw new Error('Unexpected request: '+path);
    });
    const screen=render(ContentsPage);
    await screen.getByRole('button',{name:'Create section',exact:true}).click();
    await expect.element(screen.getByRole('textbox',{name:'HTML content',exact:true})).toBeVisible();
    const source=screen.getByRole('button',{name:'HTML source',exact:true});
    if(canEditSource===true){
      await source.click();
      expect(screen.getByRole('textbox',{name:'HTML content',exact:true}).element().tagName).toBe('TEXTAREA');
    }else{
      expect(source.query()).toBeNull();
      expect(screen.getByRole('textbox',{name:'HTML content',exact:true}).element().tagName).not.toBe('TEXTAREA');
    }
    expect(api.mock.calls.some(([,init])=>init?.method==='POST'||init?.method==='PUT')).toBe(false);
  });
});

describe('direct editorial creation and contextual history',()=>{
  it('publishes a new versioned identity in one request and does not create it on checkbox change',async()=>{
    setUiLanguage('en');setTranslationLanguage('en');
    const api=vi.mocked(boApi);api.mockReset();
    const id='e'.repeat(32);
    let created=false;
    let versioned=true;
    const identity={id,kind:'section',content_key:null,parent_id:null,sort_order:0,titles:{en:'New terms'}};
    api.mockImplementation(async(path,init)=>{
      if(path==='/apibo/contents/context')return {data:{languages:[{iso_code:'en',name:'English',primary:true,active:true,pre_open:false}],multilingual:false,canEdit:true,canPublish:true}};
      if(path.startsWith('/apibo/contents/structure?'))return {data:{generation:created?1:0,items:created?[identity]:[],next:null}};
      if(path.startsWith('/apibo/contents/slug-preview?'))return {data:{slug:'new-terms'}};
      if(path==='/apibo/contents/initial-publish'){
        created=true;return {data:{id,locale:'en',slug:'new-terms',generation:2,draft_revision:null,published_revision:1}};
      }
      if(path==='/apibo/contents/'+id)return {data:{...identity,revision:versioned,revision_generation:2,breadcrumbs:[],structure_generation:1,locales:[{locale:'en',slug:'new-terms',generation:2,draft_revision:null,published_revision:1,official_version:1,has_official_versions:true}],exposure:{app:{visibility:'hidden',generation:0,eligible:true},front:{visibility:'hidden',generation:0,eligible:true}}}};
      if(path.endsWith('/revision-mode')&&init?.method==='PUT'){
        versioned=false;return {data:{revision:false,revision_generation:3}};
      }
      if(path.endsWith('/official-versions'))return {data:[{version_number:1,revision:1,published_at:'2026-12-09 16:00:00'}]};
      if(path.includes('/revisions/'))return {data:{revision:1,title:'New terms',body:'',seo_title:'New terms',seo_description:'',faq_items:null,attachments:[],cover_id:null,cover:null}};
      if(path.endsWith('/documents'))return {data:[]};
      throw new Error('Unexpected request: '+path);
    });
    const screen=render(ContentsPage);
    await screen.getByRole('button',{name:'Create section',exact:true}).click();
    const mode=screen.getByRole('checkbox',{name:'Versioning',exact:true});
    await expect.element(mode).toBeVisible();
    expect(document.querySelectorAll('.detail-heading h1')).toHaveLength(1);
    expect(document.querySelector('.page-heading')).toBeNull();
    expect(document.querySelector('.detail-heading')?.classList.contains('panel')).toBe(false);
    expect(document.querySelector('.form-main > .seo-panel.bo-panel')).not.toBeNull();
    expect(document.querySelector('.editor-panel')?.classList.contains('bo-panel')).toBe(true);
    expect(document.querySelector('.form-heading')?.classList.contains('bo-cluster')).toBe(true);
    expect(document.querySelector('.form-main > .media-panel')).not.toBeNull();
    expect(document.querySelector('.form-main > .publication-actions')).not.toBeNull();
    const input=screen.getByRole('textbox',{name:'Title',exact:true}).element();
    expect(input.classList.contains('bo-control')).toBe(true);
    expect(mode.element().classList.contains('bo-control')).toBe(false);
    for(const theme of ['light','dark']){
      document.documentElement.dataset.theme=theme;
      expect(getComputedStyle(input).borderTopColor).toBe(theme==='light'?'rgb(133, 133, 129)':'rgb(128, 128, 128)');
      expect(getComputedStyle(input).minHeight).toBe('44px');
      expect(getComputedStyle(input).borderRadius).toBe('4px');
      expect(getComputedStyle(input).backgroundColor).toBe(theme==='light'?'rgb(255, 255, 255)':'rgb(36, 36, 36)');
      expect(getComputedStyle(document.querySelector('.editor-panel')!).borderRadius).toBe('6px');
    }
    delete document.documentElement.dataset.theme;
    await expect.element(mode).not.toBeChecked();
    await mode.click();
    await expect.element(mode).toBeChecked();
    expect(document.querySelectorAll('.media-groups details[open]')).toHaveLength(0);
    expect(screen.getByText('No documents.',{exact:true}).query()).toBeNull();
    expect(screen.getByRole('region',{name:'Gallery'}).query()).toBeNull();
    await mode.click();
    await expect.element(mode).not.toBeChecked();
    await mode.click();
    await screen.getByRole('textbox',{name:'Title',exact:true}).fill('New terms');
    expect(api.mock.calls.some(([,init])=>init?.method==='POST'||init?.method==='PUT')).toBe(false);
    await expect.element(mode).toBeChecked();
    await screen.getByRole('button',{name:'Publish',exact:true}).click();
    await expect.poll(()=>api.mock.calls.filter(([,init])=>init?.method==='POST'||init?.method==='PUT').map(([path])=>path)).toEqual(['/apibo/contents/initial-publish']);
    const request=api.mock.calls.find(([path])=>path==='/apibo/contents/initial-publish');
    expect(request?.[1]?.method).toBe('POST');
    expect(JSON.parse(String(request?.[1]?.body))).toEqual({kind:'section',parent_id:null,locale:'en',title:'New terms',body:'',seo_title:'New terms',seo_description:'',revision:true});
    expect(created).toBe(true);
    await expect.element(screen.getByText('Published · Version 1',{exact:true})).toBeVisible();
    await mode.click();
    await screen.getByRole('dialog',{name:'Disable versioning?'}).getByRole('button',{name:'Disable versioning',exact:true}).click();
    await expect.element(mode).not.toBeChecked();
    await screen.getByRole('button',{name:'Version history'}).click();
    await expect.element(screen.getByRole('dialog',{name:'Version history'})).toBeVisible();
    await expect.element(screen.getByText('Version 1 · 2026-12-09 16:00:00 UTC',{exact:true})).toBeVisible();
  });
  it('opens the full form in the configured primary and reserves nothing until first save',async()=>{
    setUiLanguage('en');setTranslationLanguage('en');
    const api=vi.mocked(boApi);api.mockReset();
    const id='d'.repeat(32);
    let created=false;
    let versioned=false;
    let revisionGeneration=0;
    const identity={id,kind:'section',content_key:null,parent_id:null,sort_order:0,titles:{fr:'Nouvelle rubrique'}};
    api.mockImplementation(async(path,init)=>{
      if(path==='/apibo/contents/context')return {data:{languages:[{iso_code:'fr',name:'Français',primary:true,active:true,pre_open:false},{iso_code:'en',name:'English',primary:false,active:true,pre_open:false}],multilingual:true,canEdit:true,canPublish:true}};
      if(path.startsWith('/apibo/contents/structure?'))return {data:{generation:created?1:0,items:created?[identity]:[],next:null}};
      if(path.startsWith('/apibo/contents/slug-preview?')){
        const query=new URLSearchParams(path.split('?')[1]);
        expect(query.get('locale')).toBe('fr');
        return {data:{slug:query.get('title')==='Nouvelle rubrique'?'nouvelle-rubrique':'autre-titre'}};
      }
      if(path==='/apibo/contents/initial-draft'){
        expect(init?.method).toBe('POST');
        expect(JSON.parse(String(init?.body))).toEqual({kind:'section',parent_id:null,locale:'fr',title:'Nouvelle rubrique',body:'',seo_title:'Titre personnalisé',seo_description:''});
        created=true;return {data:{id,locale:'fr',slug:'nouvelle-rubrique-duplicate',generation:1,draft_revision:1}};
      }
      if(path==='/apibo/contents/'+id)return {data:{...identity,revision:versioned,revision_generation:revisionGeneration,breadcrumbs:[],structure_generation:1,locales:[{locale:'fr',slug:'nouvelle-rubrique-duplicate',generation:1,draft_revision:1,published_revision:null}],exposure:{app:{visibility:'hidden',generation:0,eligible:true},front:{visibility:'hidden',generation:0,eligible:true}}}};
      if(path.includes('/revisions/'))return {data:{revision:1,title:'Nouvelle rubrique',body:'',seo_title:'Titre personnalisé',seo_description:'',faq_items:null,attachments:[],cover_id:null,cover:null}};
      if(path.endsWith('/documents'))return {data:[]};
      if(path.endsWith('/revision-mode')&&init?.method==='PUT'){
        const data=JSON.parse(String(init.body));
        expect(data.revision_generation).toBe(revisionGeneration);
        if(!data.revision)expect(data.confirm_disable).toBe(true);
        versioned=data.revision;revisionGeneration++;
        return {data:{revision:versioned,revision_generation:revisionGeneration}};
      }
      if(path.endsWith('/official-versions'))return {data:[]};
      throw new Error('Unexpected request: '+path);
    });
    const screen=render(ContentsPage);
    await screen.getByRole('button',{name:'Create section',exact:true}).click();
    await expect.element(screen.getByText('First version in the primary language:',{exact:false})).toBeVisible();
    await expect.element(screen.getByRole('textbox',{name:'Slug (URL)',exact:true})).toBeDisabled();
    expect(api.mock.calls.some(([,init])=>init?.method==='POST')).toBe(false);
    await screen.getByRole('button',{name:'Cancel',exact:true}).click();
    await screen.getByRole('button',{name:'Create section',exact:true}).click();
    expect(api.mock.calls.some(([,init])=>init?.method==='POST')).toBe(false);
    const title=screen.getByRole('textbox',{name:'Title',exact:true});
    const meta=screen.getByRole('textbox',{name:'SEO title',exact:true});
    const slug=screen.getByRole('textbox',{name:'Slug (URL)',exact:true});
    await title.fill('Autre titre');
    await expect.element(meta).toHaveValue('Autre titre');
    await meta.fill('Titre personnalisé');
    await title.fill('Nouvelle rubrique');
    await expect.element(meta).toHaveValue('Titre personnalisé');
    await expect.element(slug).toHaveValue('nouvelle-rubrique');
    await expect.element(slug).toBeDisabled();
    await screen.getByRole('button',{name:'Save draft'}).click();
    await expect.element(screen.getByRole('button',{name:'Save draft'})).toBeDisabled();
    expect(created).toBe(true);
    await expect.element(slug).toHaveValue('nouvelle-rubrique-duplicate');
    const history=screen.getByRole('button',{name:'Version history'});
    expect(history.query()).toBeNull();
    const mode=screen.getByRole('checkbox',{name:'Versioning',exact:true});
    await mode.click();
    await expect.element(mode).toBeChecked();
    expect(api.mock.calls.some(([path])=>path.endsWith('/official-versions'))).toBe(false);
    await history.click();
    await expect.element(screen.getByRole('dialog',{name:'Version history'})).toBeVisible();
    await expect.element(screen.getByText('No official versions.',{exact:true})).toBeVisible();
    expect(api.mock.calls.some(([path])=>path.endsWith('/official-versions'))).toBe(true);
    await screen.getByRole('button',{name:'Close',exact:true}).click();
    await expect.poll(()=>document.querySelector('dialog.drawer')?.hasAttribute('open')).toBe(false);
    await mode.click();
    const confirm=screen.getByRole('dialog',{name:'Disable versioning?'});
    await expect.element(confirm).toBeVisible();
    await confirm.getByRole('button',{name:'Cancel',exact:true}).click();
    await expect.element(mode).toBeChecked();
    expect(revisionGeneration).toBe(1);
    await mode.click();
    await confirm.getByRole('button',{name:'Disable versioning',exact:true}).click();
    await expect.element(mode).not.toBeChecked();
    expect(revisionGeneration).toBe(2);
    expect(history.query()).toBeNull();
  });
});

import EditorialMediaList from './EditorialMediaList.svelte';

describe('revision media ordering',()=>{
  const item=(id:string,mimeType:string):Attachment=>({id,originalName:id,mimeType,size:8,visibility:'private'});
  const docs=[item('A.pdf','application/pdf'),item('X.png','image/png'),item('B.pdf','application/pdf'),item('Y.png','image/png')];
  it('reorders one MIME group without changing the other and rejects cross-group drops',()=>{
    expect(reorderAttachments(docs,'B.pdf','A.pdf',false).map(row=>row.id)).toEqual(['B.pdf','X.png','A.pdf','Y.png']);
    expect(reorderAttachments(docs,'X.png','Y.png',true).map(row=>row.id)).toEqual(['A.pdf','Y.png','B.pdf','X.png']);
    expect(reorderAttachments(docs,'X.png','A.pdf',false)).toEqual(docs);
    expect(reorderAttachments(docs,'missing','A.pdf',false)).toEqual(docs);
  });
  it('supports keyboard positioning of selected images',async()=>{
    const onMove=vi.fn();
    const screen=render(EditorialMediaList,{items:docs.filter(isCoverImage),language:'en',busy:false,canEdit:true,heading:'Revision images',empty:'No images.',onPreview:vi.fn(),onRemove:vi.fn(),onMove});
    await screen.getByRole('button',{name:'Move : Y.png'}).click();
    await screen.getByRole('group',{name:'X.png'}).getByRole('button',{name:'Insert before'}).click();
    expect(onMove).toHaveBeenCalledExactlyOnceWith('Y.png','X.png',false);
  });
  it('supports native drag handles and disables read-only reordering',async()=>{
    const onMove=vi.fn();
    const screen=render(EditorialMediaList,{items:docs.filter(row=>!isCoverImage(row)),language:'en',busy:false,canEdit:true,heading:'Revision documents',empty:'No attachments.',onPreview:vi.fn(),onRemove:vi.fn(),onMove});
    await expect.element(screen.getByRole('button',{name:'Move : B.pdf'})).toHaveAttribute('draggable','true');
    const readonly=render(EditorialMediaList,{items:docs.filter(isCoverImage),language:'en',busy:false,canEdit:false,heading:'Revision images',empty:'No images.',onPreview:vi.fn(),onRemove:vi.fn(),onMove});
    await expect.element(readonly.getByRole('button',{name:'Move : X.png'})).toBeDisabled();
  });
});


describe('deletion destination',()=>{
  it('allows the current parent or root as a destination for children and excludes the source branch',async()=>{
    const api=vi.mocked(boApi);api.mockReset();
    api.mockResolvedValueOnce({data:{generation:12,items:[{id:'source',kind:'section',content_key:null,parent_id:null,sort_order:0,titles:{en:'Source'}},{id:'target',kind:'section',content_key:null,parent_id:null,sort_order:1,titles:{en:'Target'}}],next:null}});
    const onMove=vi.fn();
    const screen=render(EditorialDestination,{source:'source',sourceParent:null,generation:12,language:'en',locale:'en',busy:false,deleting:true,onMove,onCancel:vi.fn()});
    await expect.element(screen.getByText('Target',{exact:true})).toBeVisible();
    expect(screen.getByText('Source',{exact:true}).query()).toBeNull();
    await screen.getByRole('button',{name:'Move here and delete'}).click();
    expect(onMove).toHaveBeenCalledExactlyOnceWith(null,12);
  });
});


describe('actual BO section deletion',()=>{
  it('previews counts, requires an explicit strategy and moves children to root on confirmation',async()=>{
    setUiLanguage('en');setTranslationLanguage('en');
    const api=vi.mocked(boApi);api.mockReset();
    const id='a'.repeat(32);
    let deleted=false;
    const identity={id,kind:'section',content_key:null,parent_id:null,sort_order:0,titles:{en:'Section A'}};
    api.mockImplementation(async(path,init)=>{
      if(path==='/apibo/contents/context')return {data:{languages:[{iso_code:'en',name:'English',primary:true,active:true,pre_open:false}],multilingual:false,canEdit:true,canPublish:true}};
      if(path.startsWith('/apibo/contents/structure?'))return {data:{generation:deleted?3:2,items:deleted?[]:[identity],next:null}};
      if(path==='/apibo/contents/'+id+'/deletion')return {data:{generation:2,sections:1,articles:2}};
      if(path==='/apibo/contents/'+id&&init?.method==='DELETE'){
        expect(JSON.parse(String(init.body))).toEqual({strategy:'move',target:null,generation:2});deleted=true;return {data:{generation:3}};
      }
      if(path==='/apibo/contents/'+id)return {data:{...identity,breadcrumbs:[],structure_generation:2,locales:[{locale:'en',slug:'section-a',generation:1,draft_revision:1,published_revision:null}],exposure:{app:{visibility:'hidden',generation:0,eligible:true},front:{visibility:'hidden',generation:0,eligible:true}}}};
      if(path.includes('/revisions/'))return {data:{revision:1,title:'Section A',body:'<p>Text</p>',seo_title:'',seo_description:'',faq_items:null,attachments:[],cover_id:null,cover:null}};
      if(path.endsWith('/documents'))return {data:[]};
      throw new Error('Unexpected request: '+path);
    });
    const screen=render(ContentsPage);
    await screen.getByRole('button',{name:'Open',exact:true}).click();
    await screen.getByRole('button',{name:'Delete',exact:true}).click();
    const dialog=screen.getByRole('dialog',{name:'Delete',exact:true});
    await expect.element(dialog.getByText('Subsections: 1 · Articles: 2',{exact:true})).toBeVisible();
    expect(api.mock.calls.some(([,init])=>init?.method==='DELETE')).toBe(false);
    await dialog.getByRole('radio',{name:'Move subsections and articles, then delete the section'}).click();
    await dialog.getByRole('button',{name:'Move here and delete'}).click();
    await expect.element(screen.getByRole('button',{name:'Create section',exact:true})).toBeVisible();
    expect(deleted).toBe(true);
  });
});


describe('shared media when creating a translation',()=>{
  it('displays inherited cover and gallery before the first save and submits the observed source revision',async()=>{
    setUiLanguage('en');setTranslationLanguage('fr');
    const api=vi.mocked(boApi);api.mockReset();
    const blob=new Blob([Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII='),char=>char.charCodeAt(0))],{type:'image/png'});
    vi.mocked(boApiBlob).mockReset();vi.mocked(boApiBlob).mockResolvedValue(blob);
    const id='a'.repeat(32);
    const cover={id:'b'.repeat(32),originalName:'cover.png',mimeType:'image/png',size:blob.size,visibility:'private'};
    const gallery={...cover,id:'c'.repeat(32),originalName:'gallery.png',displayName:'Gallery.png',alt:'Description française'};
    const identity={id,kind:'page',content_key:null,parent_id:null,sort_order:0,titles:{fr:'Article source'}};
    const fr={locale:'fr',slug:'source',generation:2,draft_revision:null,published_revision:1};
    const en={locale:'en',slug:'translation',generation:1,draft_revision:1,published_revision:null};
    let created=false;
    api.mockImplementation(async(path,init)=>{
      if(path==='/apibo/contents/context')return {data:{languages:[{iso_code:'fr',name:'Français',primary:true,active:true,pre_open:false},{iso_code:'en',name:'English',primary:false,active:true,pre_open:false}],multilingual:true,canEdit:true,canPublish:true}};
      if(path.startsWith('/apibo/contents/structure?'))return {data:{generation:1,items:[identity],next:null}};
      if(path==='/apibo/contents/'+id)return {data:{...identity,breadcrumbs:[],structure_generation:1,locales:created?[en,fr]:[fr],exposure:{app:{visibility:'hidden',generation:0,eligible:true},front:{visibility:'hidden',generation:0,eligible:true}}}};
      if(path.includes('/revisions/'))return {data:{revision:1,title:path.includes('/en/')?'Translation':'Article source',body:'',seo_title:'',seo_description:'',faq_items:null,cover_id:cover.id,cover,attachments:[path.includes('/en/')?{...gallery,alt:''}:gallery]}};
      if(path.endsWith('/documents'))return {data:[cover,gallery]};
      if(path.startsWith('/apibo/contents/slug-preview?'))return {data:{slug:'translation'}};
      if(path.endsWith('/en/initial-draft')&&init?.method==='POST'){
        const data=JSON.parse(String(init.body));
        expect(data.media_source).toEqual({locale:'fr',revision:1});
        expect(data.title).toBe('Translation');
        created=true;return {data:en};
      }
      throw new Error('Unexpected request: '+path);
    });
    const screen=render(ContentsPage);
    await screen.getByRole('button',{name:'Standalone articles',exact:true}).click();
    await screen.getByRole('button',{name:'Open',exact:true}).click();
    await expect.element(screen.getByRole('textbox',{name:'Title',exact:true})).toHaveValue('Article source');
    await screen.getByRole('button',{name:'Translation language'}).click();
    await screen.getByRole('option',{name:/English/}).click();
    await expect.element(screen.getByRole('textbox',{name:'Title',exact:true})).toHaveValue('');
    await expect.element(screen.getByRole('region',{name:'Cover image'}).getByRole('button',{name:'View cover',exact:true})).toBeVisible();
    await expect.element(screen.getByRole('region',{name:'Gallery',exact:true}).getByRole('group',{name:'Gallery.png',exact:true})).toBeVisible();
    expect(screen.getByText('Description française',{exact:true}).query()).toBeNull();
    await screen.getByRole('textbox',{name:'Title',exact:true}).fill('Translation');
    await screen.getByRole('button',{name:'Save draft'}).click();
    await expect.poll(()=>created).toBe(true);
    await expect.element(screen.getByRole('textbox',{name:'Title',exact:true})).toHaveValue('Translation');
  });
});
