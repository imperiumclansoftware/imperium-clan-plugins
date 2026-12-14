import { Routes } from '@angular/router';
import { lucideIcons, provideUiIcons } from 'ic-angular-uikit';
import { provideI18nDomain } from 'icc-sdk';
import { ChevronLeft, ChevronRight, Images, Lock, LockOpen, Tv, UserRound, Wrench } from 'lucide';
import { DOMAIN } from './api';

/** Routes exposées à Imperium Clan Central (relatives à /p/imperium.media). Textes traduits dans le domaine du plugin. */
export const routes: Routes = [
  {
    path: '',
    providers: [
      provideI18nDomain(DOMAIN),
      // Icônes propres au plugin, jeu « media » : un jeu « lucide » local masquerait celui de l'hôte.
      provideUiIcons([lucideIcons({ ChevronLeft, ChevronRight, Images, Lock, LockOpen, Tv, UserRound, Wrench }, 'media')]),
    ],
    children: [
      { path: '', title: 'Médias', loadComponent: () => import('./media-page').then((m) => m.MediaPage) },
      { path: ':id', title: 'Fiche', loadComponent: () => import('./item-page').then((m) => m.ItemPage) },
    ],
  },
];
