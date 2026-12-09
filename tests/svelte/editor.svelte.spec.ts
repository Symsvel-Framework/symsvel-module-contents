import { describe, it, expect } from 'vitest';
import {editingLanguage,insertionBefore,isCoverImage,coverTypes,type StructureEntry,type EditorialContext} from './presentation';

describe('editorial collection and language context',()=>{
  const context:EditorialContext={multilingual:false,canEdit:true,canPublish:true,languages:[{iso_code:'de',name:'Deutsch',primary:true,active:true,pre_open:false},{iso_code:'fr',name:'Français',primary:false,active:false,pre_open:true}]};
  it('uses the configured primary in monolingual mode without a hardcoded editorial fallback',()=>{
    expect(editingLanguage(context,'fr','fr')).toBe('de');
    expect(editingLanguage({...context,multilingual:true},'fr','de')).toBe('fr');
    expect(editingLanguage({...context,multilingual:true},'xx','xx')).toBe('de');
    expect(editingLanguage({...context,languages:[]},'fr','fr')).toBe('');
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
  it('disables structural mutation for read-only access',async()=>{
    const screen=render(EditorialCollection,{...props,canEdit:false});
    await expect.element(screen.getByRole('button',{name:'Create section'})).toBeDisabled();
    await expect.element(screen.getByRole('button',{name:'Move : Erste'})).toBeDisabled();
    await expect.element(screen.getByRole('button',{name:'Open'}).first()).toBeEnabled();
  });
});

import EditorialDestination from './EditorialDestination.svelte';
import {boApi} from '../../api/session';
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
import {setUiLanguage,setTranslationLanguage} from '../../api/locales';
import {afterEach} from 'vitest';
afterEach(()=>{setUiLanguage(null);setTranslationLanguage(null);});

describe('actual BO cover form',()=>{
  it('selects and removes a raster cover independently of attachments and saves the reference',async()=>{
    setUiLanguage('en');
    const id='a'.repeat(32),image={id:'b'.repeat(32),originalName:'cover.png',mimeType:'image/png',size:64,visibility:'private'};
    const pdf={id:'c'.repeat(32),originalName:'manual.pdf',mimeType:'application/pdf',size:128,visibility:'private'};
    const identity={id,kind:'section',content_key:null,parent_id:null,sort_order:0,titles:{en:'Section A'}};
    let cover_id:string|null=null;
    let generation=1;
    const api=vi.mocked(boApi);
    api.mockReset();
    api.mockImplementation(async (path,init)=>{
      if(path==='/apibo/contents/context')return {data:{languages:[{iso_code:'en',name:'English',primary:true,active:true,pre_open:false}],multilingual:false,canEdit:true,canPublish:true}};
      if(path.startsWith('/apibo/contents/structure?'))return {data:{generation:1,items:[identity],next:null}};
      if(path==='/apibo/contents/'+id)return {data:{...identity,breadcrumbs:[],structure_generation:1,locales:[{locale:'en',slug:'section-a',generation,draft_revision:generation,published_revision:null}],exposure:{app:{visibility:'hidden',generation:0,eligible:true},front:{visibility:'hidden',generation:0,eligible:true}}}};
      if(path.includes('/revisions/'))return {data:{revision:generation,title:'Section A',body:'<p>Text</p>',seo_title:'',seo_description:'',faq_items:null,attachments:[],cover_id,cover:cover_id?image:null}};
      if(path.endsWith('/history'))return {data:[]};
      if(path.endsWith('/documents'))return {data:[image,pdf]};
      if(path.endsWith('/draft')&&init?.method==='PUT'){
        const body=JSON.parse(String(init.body));
        cover_id=body.cover_id;generation++;
        return {data:{generation,draft_revision:generation}};
      }
      throw new Error('Unexpected request: '+path);
    });
    const screen=render(ContentsPage);
    await screen.getByRole('button',{name:'Open',exact:true}).click();
    const region=screen.getByRole('region',{name:'Cover image'});
    await expect.element(region.getByText('cover.png',{exact:true})).toBeVisible();
    expect(region.getByText('manual.pdf',{exact:true}).query()).toBeNull();
    await region.getByRole('button',{name:'Select',exact:true}).click();
    await expect.element(region.getByRole('button',{name:'Remove cover'})).toBeEnabled();
    await expect.element(screen.getByText('No attachments.',{exact:true})).toBeVisible();
    await screen.getByRole('button',{name:'Save draft'}).click();
    await expect.element(screen.getByRole('button',{name:'Save draft'})).toBeDisabled();
    expect(cover_id).toBe(image.id);
    const saved=api.mock.calls.find(([path,init])=>path.endsWith('/draft')&&init?.method==='PUT');
    expect(JSON.parse(String(saved?.[1]?.body)).attachments).toEqual([]);
    await region.getByRole('button',{name:'Remove cover'}).click();
    await screen.getByRole('button',{name:'Save draft'}).click();
    await expect.element(screen.getByRole('button',{name:'Save draft'})).toBeDisabled();
    expect(cover_id).toBeNull();
  });
});
