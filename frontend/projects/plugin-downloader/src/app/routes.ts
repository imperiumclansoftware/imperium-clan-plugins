import { Routes } from '@angular/router';
import { lucideIcons, provideUiIcons } from 'ic-angular-uikit';
import { provideI18nDomain } from 'icc-sdk';
import { ChevronLeft, ChevronRight, Maximize2 } from 'lucide';
import { DOMAIN } from './api';

/** Routes exposées à Imperium Clan Central (relatives à /p/imperium.downloader). Textes traduits dans le domaine du plugin. */
export const routes: Routes = [
  {
    path: '',
    providers: [
      provideI18nDomain(DOMAIN),
      // Icônes propres au plugin, jeu « dl » : un jeu « lucide » local masquerait celui de l'hôte.
      provideUiIcons([lucideIcons({ ChevronLeft, ChevronRight, Maximize2 }, 'dl')]),
    ],
    children: [{ path: '', title: 'Téléchargements', loadComponent: () => import('./downloads-page').then((m) => m.DownloadsPage) }],
  },
];
