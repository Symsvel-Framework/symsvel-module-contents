import {describe,it,expect,vi} from 'vitest';
import {render} from 'vitest-browser-svelte';
import PublicPage from './PublicPage.svelte';
import {coverUrl,variantUrl,attachmentUrl,editorialHref,type EditorialPage} from './public-page';

const {request}=vi.hoisted(()=>({request:vi.fn()}));
vi.mock('../../api/client',()=>({api:request,publicApi:request,apiBaseUrl:()=> 'https://api.example.test'}));

const cover={id:'b'.repeat(32),originalName:'cover.png',mimeType:'image/png',size:64,visibility:'private' as const};
const content:EditorialPage={id:'a'.repeat(32),kind:'section',locale:'en',slug:'section-a',revision:4,title:'Section A',body:'<p>Public text</p>',seo_title:'',seo_description:'',cover,attachments:[]};

describe('public revision cover',()=>{
  it('renders only the cover of the requested published scope, locale and revision',async()=>{
    request.mockReset();request.mockResolvedValue({data:content});
    const screen=render(PublicPage,{locale:'en',slug:'section-a'});
    await expect.element(screen.getByRole('heading',{name:'Section A',exact:true})).toBeVisible();
    const path=String(request.mock.calls[0][0]);
    const scope=path.split('/')[3];
    expect(['app','front']).toContain(scope);
    expect(document.querySelector('img.editorial-cover')?.getAttribute('src')).toBe('https://api.example.test/apiopen/contents/'+scope+'/en/id/'+content.id+'/revisions/4/cover/'+cover.id);
    expect(document.querySelector('img.editorial-cover')?.getAttribute('alt')).toBe('');
  });
  it('renders the published alternative text and gallery display name as text',async()=>{
    request.mockReset();request.mockResolvedValue({data:{...content,cover:{...cover,alt:'Illustration of the explanation'},attachments:[{...cover,id:'c'.repeat(32),displayName:'Gallery image.png'}]}});
    const screen=render(PublicPage,{locale:'en',slug:'section-a'});
    await expect.element(screen.getByRole('heading',{name:'Section A',exact:true})).toBeVisible();
    expect(document.querySelector('img.editorial-cover')?.getAttribute('alt')).toBe('Illustration of the explanation');
    await expect.element(screen.getByRole('link',{name:'Gallery image.png',exact:true})).toBeVisible();
    expect(screen.getByRole('link',{name:'cover.png',exact:true}).query()).toBeNull();
  });
  it('rejects invalid cover identities, locale, revision and non-raster MIME',()=>{
    expect(coverUrl({...content,cover:null})).toBeNull();
    expect(coverUrl({...content,cover:{...cover,id:'../unsafe'}})).toBeNull();
    expect(coverUrl({...content,cover:{...cover,mimeType:'image/svg+xml'}})).toBeNull();
    expect(coverUrl({...content,locale:'en/invalid'})).toBeNull();
    expect(coverUrl({...content,revision:0})).toBeNull();
  });
  it('uses only ready managed projections and never falls back to original downloads',async()=>{
    const url='https://cdn.example.test/media/image-projections/'+'d'.repeat(32)+'.png';
    const modal='https://cdn.example.test/media/image-projections/'+'e'.repeat(32)+'.png';
    const image={...cover,id:'c'.repeat(32),displayName:'Managed image',alt:'Localized alt',variants:{list:url,modal}};
    const missing={...cover,id:'f'.repeat(32),variants:{}};
    request.mockReset();request.mockResolvedValue({data:{...content,cover:{...cover,variants:{cover:url}},attachments:[image,missing]}});
    const screen=render(PublicPage,{locale:'en',slug:'section-a'});
    await expect.element(screen.getByRole('heading',{name:'Section A',exact:true})).toBeVisible();
    expect(document.querySelector('img.editorial-cover')?.getAttribute('src')).toBe(url);
    await expect.element(screen.getByRole('link',{name:'Managed image',exact:true})).toHaveAttribute('href',modal);
    await expect.element(screen.getByRole('img',{name:'Localized alt'})).toHaveAttribute('src',url);
    expect(document.querySelectorAll('a[href*="/documents/"]')).toHaveLength(0);
    expect(coverUrl({...content,cover:{...cover,variants:{}}})).toBeNull();
    expect(attachmentUrl(content,missing)).toBeNull();
    expect(variantUrl({...image,variants:{list:'javascript:alert(1)'}},'list')).toBeNull();
    expect(variantUrl({...image,variants:{list:'https://cdn.example.test/private/source.png'}},'list')).toBeNull();
  });
  it('does not render a missing cover',async()=>{
    request.mockReset();request.mockResolvedValue({data:{...content,cover:null}});
    const screen=render(PublicPage,{locale:'en',slug:'section-a'});
    await expect.element(screen.getByRole('heading',{name:'Section A',exact:true})).toBeVisible();
    expect(document.querySelector('img.editorial-cover')).toBeNull();
  });
});

describe('public section navigation',()=>{
  it('renders ordered links and loads the next page within the same published collection',async()=>{
    const parent={id:'c'.repeat(32),kind:'section',slug:'parent',title:'Parent'};
    const sub={id:'d'.repeat(32),kind:'section',slug:'sub',title:'Subsection A'};
    const first={id:'e'.repeat(32),kind:'page',slug:'article-a',title:'Article A'};
    const second={id:'f'.repeat(32),kind:'page',slug:'article-b',title:'Article B'};
    request.mockReset();request.mockResolvedValueOnce({data:{...content,navigation:{parent,sections:{items:[sub],next:null},articles:{items:[first],next:50}}}});
    request.mockResolvedValueOnce({data:{items:[first,second],next:null}});
    const screen=render(PublicPage,{locale:'en',slug:'section-a'});
    await expect.element(screen.getByRole('link',{name:'Parent',exact:true})).toHaveAttribute('href','/pages/en/parent');
    await expect.element(screen.getByRole('link',{name:'Subsection A',exact:true})).toHaveAttribute('href','/pages/en/sub');
    await expect.element(screen.getByRole('link',{name:'Article A',exact:true})).toHaveAttribute('href','/pages/en/article-a');
    await screen.getByRole('button',{name:'Show more'}).click();
    await expect.element(screen.getByRole('link',{name:'Article B',exact:true})).toHaveAttribute('href','/pages/en/article-b');
    expect(document.querySelectorAll('a[href="/pages/en/article-a"]')).toHaveLength(1);
    expect(String(request.mock.calls[1][0])).toContain('/en/id/'+content.id+'/children/page?offset=50');
  });
  it('rejects unsafe slugs without using arbitrary URLs',()=>{
    expect(editorialHref('en',{id:'a',kind:'page',title:'X',slug:'../x'})).toBeNull();
    expect(editorialHref('en',{id:'a',kind:'page',title:'X',slug:'https://example.test'})).toBeNull();
  });
});
