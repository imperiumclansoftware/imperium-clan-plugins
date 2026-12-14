import { ChangeDetectionStrategy, Component } from '@angular/core';

/** Coquille du mode autonome (ng serve plugin-ninjas) : le plugin n'a pas de page, seulement des widgets. */
@Component({
  selector: 'nj-root',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<p>Plugin de service API Ninjas : widgets du tableau de bord d’Imperium Clan Central.</p>`,
})
export class App {}
