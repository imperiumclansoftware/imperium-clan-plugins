import { Routes } from '@angular/router';
import { fontAwesomeSvg, provideUiIcons } from 'ic-angular-uikit';
import { provideI18nDomain } from 'icc-sdk';
import { faArrowLeft, faClock, faImages, faLock, faLockOpen, faTriangleExclamation, faTv } from '@fortawesome/free-solid-svg-icons';
import { DOMAIN } from './api';

/** Routes exposées à Imperium Clan Central (relatives à /p/imperium.celebrities). Textes traduits dans le domaine du plugin. */
export const routes: Routes = [
  {
    path: '',
    providers: [
      provideI18nDomain(DOMAIN),
      // Icônes propres au plugin, jeu « celeb » : un jeu « fa » local masquerait celui de l'hôte.
      provideUiIcons([fontAwesomeSvg([faArrowLeft, faClock, faImages, faLock, faLockOpen, faTriangleExclamation, faTv], 'celeb')]),
    ],
    children: [
      { path: '', title: 'Célébrités', loadComponent: () => import('./people-page').then((m) => m.PeoplePage) },
      { path: 'tmdb/:id', title: 'Célébrité', loadComponent: () => import('./person-page').then((m) => m.PersonPage) },
      { path: ':id', title: 'Fiche', loadComponent: () => import('./sheet-page').then((m) => m.SheetPage) },
    ],
  },
];
