import {describe,it,expect,vi} from 'vitest';
import {render} from 'vitest-browser-svelte';
import PublicPage from './PublicPage.svelte';
import {coverUrl,type EditorialPage} from './public-page';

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
  it('rejects invalid cover identities, locale, revision and non-raster MIME',()=>{
    expect(coverUrl({...content,cover:null})).toBeNull();
    expect(coverUrl({...content,cover:{...cover,id:'../unsafe'}})).toBeNull();
    expect(coverUrl({...content,cover:{...cover,mimeType:'image/svg+xml'}})).toBeNull();
    expect(coverUrl({...content,locale:'en/invalid'})).toBeNull();
    expect(coverUrl({...content,revision:0})).toBeNull();
  });
  it('does not render a missing cover',async()=>{
    request.mockReset();request.mockResolvedValue({data:{...content,cover:null}});
    const screen=render(PublicPage,{locale:'en',slug:'section-a'});
    await expect.element(screen.getByRole('heading',{name:'Section A',exact:true})).toBeVisible();
    expect(document.querySelector('img.editorial-cover')).toBeNull();
  });
});
