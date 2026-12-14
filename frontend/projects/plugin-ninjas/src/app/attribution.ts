import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { NinjasStatus } from './api';

/** Mention « Données fournies par API Ninjas », exigée par l'offre gratuite, en pied de chaque widget. */
@Component({
  selector: 'nj-attribution',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<a [href]="status().attribution.url" target="_blank" rel="noopener noreferrer">{{ status().attribution.text }}</a>`,
  styles: `
    :host { display: block; font-size: .7rem; color: var(--ui-color-text-muted); }
    a { color: inherit; }
  `,
})
export class Attribution {
  readonly status = input.required<NinjasStatus>();
}
