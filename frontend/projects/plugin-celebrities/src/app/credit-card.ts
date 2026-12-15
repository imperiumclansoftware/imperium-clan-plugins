import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, input, output } from '@angular/core';
import { RouterLink } from '@angular/router';
import { UiBadge, UiButton } from 'ic-angular-uikit';
import { TmdbClient, TranslatePipe } from 'icc-sdk';
import { SheetCredit } from './api';
import { AssetPipe } from './asset';

/**
 * Œuvre de la filmographie en carte : renvoie vers sa fiche Médias ; sans fiche, la crée au clic quand le membre en a
 * le droit (`open`), sinon renvoie vers TMDB.
 */
@Component({
  selector: 'celeb-credit-card',
  imports: [AssetPipe, NgTemplateOutlet, RouterLink, TranslatePipe, UiBadge, UiButton],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @let cr = credit();
    <ng-template #body>
      <span class="poster">
        @if (cr.media?.posterUrl; as poster) {
          <img [src]="poster | asset" alt="" loading="lazy" width="185" height="278" />
        } @else if (tmdb.imageUrl(cr.posterPath, 'w185'); as src) {
          <img [src]="src" alt="" loading="lazy" width="185" height="278" />
        } @else {
          <span class="noposter" aria-hidden="true">🎬</span>
        }
        @if (busy()) { <span class="busy">{{ 'Création de la fiche…' | t }}</span> }
      </span>
      <strong class="title">{{ cr.title }}</strong>
      <span class="meta">{{ cr.date ? cr.date.slice(0, 4) : ('À venir' | t) }}@if (cr.roles.length > 0) { · {{ cr.roles.join(', ') }} }</span>
    </ng-template>

    @if (cr.media; as m) {
      <a class="card" [routerLink]="m.url" [attr.aria-label]="cr.title"><ng-container [ngTemplateOutlet]="body" /></a>
    } @else if (canCreate() && cr.tmdbId) {
      <button type="button" class="card" [disabled]="busy()" [attr.aria-label]="'Ouvrir la fiche de {title}' | t: { title: cr.title }" (click)="open.emit(cr)">
        <ng-container [ngTemplateOutlet]="body" />
      </button>
    } @else if (cr.tmdbId) {
      <a class="card" [href]="'https://www.themoviedb.org/' + cr.kind + '/' + cr.tmdbId" target="_blank" rel="noopener noreferrer"><ng-container [ngTemplateOutlet]="body" /></a>
    } @else {
      <span class="card static"><ng-container [ngTemplateOutlet]="body" /></span>
    }
    <span class="badges">
      @if (cr.media) {
        <ui-badge tone="success" pill icon="fa:clapperboard">{{ 'Fiche Médias' | t }}</ui-badge>
      } @else if (!canCreate() && cr.tmdbId) {
        <ui-badge tone="neutral" pill icon="fa:arrow-up-right-from-square">TMDB</ui-badge>
      }
      @if (removable()) {
        <button uiButton size="sm" variant="ghost" icon="fa:xmark" [attr.aria-label]="'Retirer' | t" (click)="remove.emit(cr)"></button>
      }
    </span>
  `,
  styles: `
    :host { display: grid; gap: .35rem; align-content: start; min-inline-size: 0; }
    .card { display: grid; gap: .3rem; padding: 0; border: 0; background: none; color: inherit; text-align: start; text-decoration: none; font: inherit; cursor: pointer; min-inline-size: 0; }
    .card.static { cursor: default; }
    .card:disabled { cursor: progress; }
    .poster { position: relative; display: block; border-radius: .5rem; overflow: hidden; background: var(--ui-color-surface-muted, #222); aspect-ratio: 2 / 3; }
    .poster img { display: block; inline-size: 100%; block-size: 100%; object-fit: cover; transition: transform .2s; }
    .card:not(.static):hover .poster img, .card:focus-visible .poster img { transform: scale(1.04); }
    .card:not(.static):hover .title { text-decoration: underline; }
    .noposter { display: grid; place-items: center; block-size: 100%; font-size: 2.5rem; }
    .busy { position: absolute; inset: 0; display: grid; place-items: center; padding: .5rem; text-align: center; font-size: .8rem; background: #000b; color: #fff; }
    .title { overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
    .meta { font-size: .8rem; color: var(--ui-color-text-muted); overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
    .badges { display: flex; flex-wrap: wrap; gap: .25rem; align-items: center; }
  `,
})
export class CreditCard {
  protected readonly tmdb = inject(TmdbClient);

  readonly credit = input.required<SheetCredit>();
  /** Le membre peut créer la fiche Médias (plugin actif + droit imperium.media.edit). */
  readonly canCreate = input(false);
  readonly busy = input(false);
  readonly removable = input(false);
  readonly open = output<SheetCredit>();
  readonly remove = output<SheetCredit>();
}
