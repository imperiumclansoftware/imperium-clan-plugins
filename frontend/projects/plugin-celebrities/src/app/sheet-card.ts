import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from 'icc-sdk';
import { DEPARTMENTS, SheetSummary } from './api';
import { AssetPipe } from './asset';

/** Carte d'une fiche locale : portrait, nom, métiers, années. */
@Component({
  selector: 'celeb-sheet-card',
  imports: [AssetPipe, RouterLink, TranslatePipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @let s = sheet();
    <a class="card" [routerLink]="['/p/imperium.celebrities', s.id]">
      @if (s.portraitUrl) {
        <img [src]="s.portraitUrl | asset" alt="" loading="lazy" width="185" height="278" />
      } @else {
        <span class="nophoto" aria-hidden="true">👤</span>
      }
      <strong class="name">{{ s.name }}</strong>
      @if (s.occupations.length > 0) {
        <span class="meta">{{ s.occupations.slice(0, 2).join(', ') }}</span>
      } @else if (department(s.department); as dep) {
        <span class="meta">{{ dep | t }}</span>
      }
      @if (s.birthDate) {
        <span class="meta">{{ s.birthDate.slice(0, 4) }}@if (s.deathDate) { – {{ s.deathDate.slice(0, 4) }} }</span>
      }
    </a>
  `,
  styles: `
    .card { display: grid; gap: .3rem; align-content: start; min-inline-size: 0; color: inherit; text-decoration: none; }
    .card:hover .name, .card:focus-visible .name { text-decoration: underline; }
    img, .nophoto { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .5rem; background: var(--ui-color-surface-muted, #222); }
    .nophoto { display: grid; place-items: center; font-size: 2.5rem; }
    .name { line-height: 1.2; }
    .meta { font-size: .8rem; color: var(--ui-color-text-muted); }
  `,
})
export class SheetCard {
  readonly sheet = input.required<SheetSummary>();

  protected department(code: string | null): string | null {
    return code ? (DEPARTMENTS[code] ?? null) : null;
  }
}
