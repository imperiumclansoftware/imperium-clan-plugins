import { Routes } from '@angular/router';
import { provideI18nDomain } from 'icc-sdk';
import { DOMAIN } from './files-api';

/** Routes exposées à Imperium Clan Central (relatives à /p/imperium.files). Textes traduits dans le domaine du plugin. */
export const routes: Routes = [
  {
    path: '',
    providers: [provideI18nDomain(DOMAIN)],
    children: [{ path: '', title: 'Fichiers', loadComponent: () => import('./files-page').then((m) => m.FilesPage) }],
  },
];
