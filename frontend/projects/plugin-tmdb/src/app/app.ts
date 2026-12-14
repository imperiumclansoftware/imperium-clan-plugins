import { ChangeDetectionStrategy, Component } from '@angular/core';

/** Coquille du mode autonome (ng serve plugin-tmdb) : le plugin n'a pas de page, seulement des widgets. */
@Component({
  selector: 'tmdb-root',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<p>Plugin de service TMDB : widgets du tableau de bord d’Imperium Clan Central.</p>`,
})
export class App {}
