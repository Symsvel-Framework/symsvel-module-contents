import { describe, it, expect } from 'vitest';
import { sourceToEditor, replaceEditorContent, editorToSource, formatSelection } from './visual-editor';

describe('editorial DOM boundary', () => {
  it('keeps links inert, round-trips the allowed subset and preserves title', () => {
    const root = document.createElement('div');
    expect(replaceEditorContent(root, '<h2>Title</h2><p><a href="https://example.com" title="Link">Link</a></p>')).toBe(true);
    expect(root.querySelector('a')?.hasAttribute('href')).toBe(false);
    expect(root.querySelector('a')?.getAttribute('data-editorial-href')).toBe('https://example.com');
    expect(editorToSource(root)).toContain('href="https://example.com"');
    expect(editorToSource(root)).toContain('title="Link"');
  });
  it('refuses active elements, unexpected attributes and unsafe links', () => {
    for(const html of ['<img src=x>', '<p onclick="alert(1)">Text</p>', '<a href="javascript:alert(1)">Bad</a>', '<svg></svg>', '<a href="https://u:p@example.com">Bad</a>']) {
      expect(sourceToEditor(document, html)).toBeNull();
    }
  });
  it('formats a selected inline range without executing a browser command', () => {
    const root = document.createElement('div');
    expect(replaceEditorContent(root,'<p>Hello world</p>')).toBe(true);
    const range = document.createRange();
    range.setStart(root.firstChild!.firstChild!,0);
    range.setEnd(root.firstChild!.firstChild!,5);
    expect(formatSelection(root,range,'strong')).not.toBeNull();
    expect(editorToSource(root)).toBe('<p><strong>Hello</strong> world</p>');
  });
});

import {editingLanguage,insertionBefore,type StructureEntry,type EditorialContext} from './presentation';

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
vi.mock('../../api/session',()=>({boApi:vi.fn()}));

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
