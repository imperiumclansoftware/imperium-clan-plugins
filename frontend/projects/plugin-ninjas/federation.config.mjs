import {
  withNativeFederation,
  fromPackageJson,
  mappingsFromWorkspace,
} from '@angular-architects/native-federation/config';

export default withNativeFederation({
  // Le nom du remote DOIT être l'identifiant du plugin (vérifié à l'installation).
  name: 'imperium.ninjas',

  exposes: {
    // Plugin de service : pas de pages, seulement les widgets du tableau de bord de l'accueil.
    './widgets': './projects/plugin-ninjas/src/app/widgets.ts',
  },

  shared: fromPackageJson({
    singleton: true,
    strictVersion: true,
    requiredVersion: 'auto',
    build: 'package',
  }).patch(['@angular/*'], { includeSecondaries: { keepAll: true } }),

  // SDK d'Imperium Clan Central : une seule instance pour l'hôte et tous les plugins.
  sharedMappings: mappingsFromWorkspace({ singleton: true }).only(['icc-sdk']).get(),

  // Font Awesome n'est pas partagé : le plugin n'embarque que les icônes qu'il importe.
  skip: ['rxjs/ajax', 'rxjs/fetch', 'rxjs/testing', 'rxjs/webSocket', /^@fortawesome\//],

  features: {
    denseChunking: true,
    denseExternals: true,
    strictImports: false,
  },
});
