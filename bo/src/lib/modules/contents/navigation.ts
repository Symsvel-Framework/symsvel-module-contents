import fr from '../../translations/contents/fr';
import en from '../../translations/contents/en';

export const boNavigation = {
  path: '/contents', label: { fr: fr.title, en: en.title }, resource: 'contents', action: 'list', probe: '/apibo/contents'
} as const;
