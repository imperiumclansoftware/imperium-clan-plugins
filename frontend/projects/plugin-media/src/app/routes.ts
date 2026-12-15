import { Routes } from '@angular/router';
import { fontAwesomeSvg, provideUiIcons } from 'ic-angular-uikit';
import { provideI18nDomain } from 'icc-sdk';
import { faArrowLeft, faChevronLeft, faChevronRight, faImages, faLock, faLockOpen, faTv, faUser, faWrench } from '@fortawesome/free-solid-svg-icons';
import { DOMAIN } from './api';

/** Routes exposées à Imperium Clan Central (relatives à /p/imperium.media). Textes traduits dans le domaine du plugin. */
export const routes: Routes = [
  {
    path: '',
    providers: [
      provideI18nDomain(DOMAIN),
      // Icônes propres au plugin, jeu « media » : un jeu « fa » local masquerait celui de l'hôte.
      provideUiIcons([fontAwesomeSvg([faArrowLeft, faChevronLeft, faChevronRight, faImages, faLock, faLockOpen, faTv, faUser, faWrench], 'media')]),
    ],
    children: [
      { path: '', title: 'Médias', loadComponent: () => import('./media-page').then((m) => m.MediaPage) },
      { path: ':id', title: 'Fiche', loadComponent: () => import('./item-page').then((m) => m.ItemPage) },
    ],
  },
];
