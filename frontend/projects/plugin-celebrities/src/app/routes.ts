import { Routes } from '@angular/router';
import { lucideIcons, provideUiIcons } from 'ic-angular-uikit';
import { provideI18nDomain } from 'icc-sdk';
import { Clock, Images, Lock, LockOpen, TriangleAlert, Tv } from 'lucide';
import { DOMAIN } from './api';

/** Routes exposées à Imperium Clan Central (relatives à /p/imperium.celebrities). Textes traduits dans le domaine du plugin. */
export const routes: Routes = [
  {
    path: '',
    providers: [
      provideI18nDomain(DOMAIN),
      // Icônes propres au plugin, jeu « celeb » : un jeu « lucide » local masquerait celui de l'hôte.
      provideUiIcons([lucideIcons({ Clock, Images, Lock, LockOpen, TriangleAlert, Tv }, 'celeb')]),
    ],
    children: [
      { path: '', title: 'Célébrités', loadComponent: () => import('./people-page').then((m) => m.PeoplePage) },
      { path: 'tmdb/:id', title: 'Célébrité', loadComponent: () => import('./person-page').then((m) => m.PersonPage) },
      { path: ':id', title: 'Fiche', loadComponent: () => import('./sheet-page').then((m) => m.SheetPage) },
    ],
  },
];
