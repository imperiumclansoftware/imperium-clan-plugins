import { Routes } from '@angular/router';
import { provideI18nDomain } from 'icc-sdk';

/** Routes exposées à Imperium Clan Central (relatives à /p/imperium.hello). Textes traduits dans le domaine du plugin. */
export const routes: Routes = [
  {
    path: '',
    providers: [provideI18nDomain('imperium.hello')],
    children: [{ path: '', title: 'Salutations', loadComponent: () => import('./greetings').then((m) => m.Greetings) }],
  },
];
