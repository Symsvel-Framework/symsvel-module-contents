import {describe,it,expect,vi} from 'vitest';
import {render} from 'vitest-browser-svelte';
import ProfileAcceptances from './ProfileAcceptances.svelte';
import tab from './ProfileTab';
import {acceptanceCopy,acceptanceMedia,type AcceptanceSummary} from './acceptances';
const {request,binary}=vi.hoisted(()=>({request:vi.fn(),binary:vi.fn()}));
vi.mock('../../api/session',()=>({appApi:request,appApiBlob:binary}));
const item:AcceptanceSummary={content_id:'a'.repeat(32),locale:'fr',version_number:1,accepted_at:'2026-12-09T15:00:00Z',title:'Conditions initiales'};
const file={id:'b'.repeat(32),originalName:'notice.txt',mimeType:'text/plain',size:4,sha256:'c'.repeat(64)};
describe('authenticated acceptance profile',()=>{
  it('uses native optional profile availability and FR/EN fallback',async()=>{
    request.mockReset();request.mockResolvedValueOnce({data:{items:[],next:null}}).mockResolvedValueOnce({data:{items:[item],next:null}});
    expect(await tab.available()).toBe(false);expect(await tab.available()).toBe(true);
    expect(tab.title('fr')).toBe('Mes acceptations');expect(tab.title('en')).toBe('My acceptances');expect(tab.title('xx')).toBe('My acceptances');
    for(const key of ['acceptanceTitle','acceptanceIntro','acceptanceEmpty','acceptanceVersion','acceptanceDate','acceptanceLanguage','acceptanceView','acceptanceDownload','acceptanceClose','acceptanceUnavailable','acceptanceRefresh'] as const){
      expect(acceptanceCopy('fr',key)).not.toBe(key);expect(acceptanceCopy('en',key)).not.toBe(key);expect(acceptanceCopy('xx',key)).toBe(acceptanceCopy('en',key));
    }
  });
  it('reads the exact historical proof through authenticated paths only',async()=>{
    request.mockReset();binary.mockReset();
    request.mockResolvedValueOnce({data:{items:[item],next:null}});
    request.mockResolvedValueOnce({data:{...item,snapshot_sha256:'d'.repeat(64),snapshot:{revision:7,published_at:'2026-12-09T14:00:00Z',title:item.title,kind:'legal',body:'<p>Ancien texte accepté.</p>',faq_items:null,cover:null,attachments:[file,{...file,id:'e'.repeat(32),originalName:'original.png',mimeType:'image/png',displayName:'Illustration.png',alt:'Description historique'}]}}});
    const screen=render(ProfileAcceptances,{language:'en'});
    await expect.element(screen.getByRole('heading',{name:item.title,exact:true})).toBeVisible();
    await screen.getByRole('button',{name:'View accepted document'}).click();
    await expect.element(screen.getByText('Ancien texte accepté.',{exact:true})).toBeVisible();
    await expect.element(screen.getByRole('button',{name:'Download',exact:true}).first()).toBeVisible();
    await expect.element(screen.getByText('Description historique',{exact:false})).toBeVisible();
    expect(document.body.textContent).toContain('Illustration.png');
    expect(request.mock.calls.map(([path])=>path)).toEqual(['/api/contents/acceptances','/api/contents/acceptances/'+item.content_id+'/fr/1']);
    binary.mockResolvedValue(new Blob(['text'],{type:'text/plain'}));
    await acceptanceMedia(item,file);
    expect(binary.mock.calls[0][0]).toBe('/api/contents/acceptances/'+item.content_id+'/fr/1/media/'+file.id);
    expect(binary.mock.calls[0][1]).toEqual({mimeType:'text/plain',maxBytes:4});
    await screen.getByRole('button',{name:'Close',exact:true}).click();
    await expect.element(screen.getByRole('button',{name:'View accepted document'})).toBeVisible();
  });
});
