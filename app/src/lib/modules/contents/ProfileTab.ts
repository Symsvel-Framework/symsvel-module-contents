import ProfileAcceptances from './ProfileAcceptances.svelte';
import { acceptanceCopy, listAcceptances } from './acceptances';

export default {
  id: 'acceptances',
  title: (language:string):string => acceptanceCopy(language,'acceptanceTitle'),
  available: async ():Promise<boolean> => {
    try { return (await listAcceptances()).items.length>0; } catch { return false; }
  },
  component: ProfileAcceptances
};
