import { initFederation } from '@angular-architects/native-federation';

// Mode autonome (ng serve plugin-downloader) uniquement : dans Imperium Clan Central, seul ./routes est chargé.
initFederation({}, { hostRemoteEntry: { url: './remoteEntry.json' } })
  .then(() => import('./bootstrap'))
  .catch((err: unknown) => console.error(err));
