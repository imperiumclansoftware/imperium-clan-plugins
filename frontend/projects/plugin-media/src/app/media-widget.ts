import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { UiCarousel, UiCarouselSlide, UiSelect, UiSelectOption, UiSwitch, UiWidgetFront, UiWidgetSettings, injectUiWidgetContext } from 'ic-angular-uikit';
import { I18n, TranslatePipe, i18nKey, provideI18nDomain } from 'icc-sdk';
import { map } from 'rxjs';
import { DOMAIN, MediaSummary } from './api';
import { assetUrl } from './asset';

/** Réglages d'une instance du widget, enregistrés avec la disposition du tableau de bord. */
interface MediaWidgetConfig {
  kind: 'all' | 'movie' | 'tv';
  order: 'added' | 'release' | 'vote';
  autoplay: boolean;
}

const KIND_LABELS: Record<MediaWidgetConfig['kind'], string> = {
  all: i18nKey('Films et séries'),
  movie: i18nKey('Films'),
  tv: i18nKey('Séries TV'),
};
const ORDER_LABELS: Record<MediaWidgetConfig['order'], string> = {
  added: i18nKey('Dernières fiches'),
  release: i18nKey('Dernières sorties'),
  vote: i18nKey('Mieux notés'),
};

/**
 * Widget « Médias » : carrousel d'affiches des fiches films / séries — dernières ajoutées, dernières sorties ou mieux
 * notées (au choix pour chaque widget) ; chaque affiche ouvre la fiche.
 */
@Component({
  selector: 'media-widget',
  imports: [FormsModule, RouterLink, TranslatePipe, UiCarousel, UiCarouselSlide, UiSelect, UiSwitch, UiWidgetFront, UiWidgetSettings],
  providers: [provideI18nDomain(DOMAIN)],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        <p class="caption">{{ caption() }}</p>
        @if (items.error()) {
          <p class="muted">{{ 'Les fiches sont indisponibles pour le moment.' | t }}</p>
        } @else if (items.value(); as list) {
          @if (list.length === 0) {
            <p class="muted">{{ 'Aucune fiche pour le moment.' | t }}</p>
          } @else {
            <ui-carousel class="carousel" [ariaLabel]="caption()" [slidesPerView]="20" [autoplay]="autoplay() ? 6000 : 0"
                         [previousLabel]="'Précédent' | t" [nextLabel]="'Suivant' | t" [pauseLabel]="'Pause' | t" [playLabel]="'Lecture' | t">
              @for (item of list; track item.id) {
                <ui-carousel-slide [label]="item.title">
                  <a class="card" [routerLink]="item.url">
                    @if (asset(item.posterUrl); as src) {
                      <img [src]="src" alt="" loading="lazy" decoding="async" />
                    } @else {
                      <span class="noposter" aria-hidden="true">🎬</span>
                    }
                    <span class="title">{{ item.title }}</span>
                    <span class="meta">{{ item.year }}@if (item.vote) { · ★ {{ i18n.number(item.vote, { maximumFractionDigits: 1 }) }} }</span>
                  </a>
                </ui-carousel-slide>
              }
            </ui-carousel>
          }
        } @else {
          <p class="muted">{{ 'Chargement…' | t }}</p>
        }
      </div>
    </ng-template>

    <ng-template uiWidgetSettings>
      <div class="settings">
        <ui-select [label]="'Contenus' | t" [options]="kindOptions()" [ngModel]="kind()" (ngModelChange)="ctx.updateConfig({ kind: $event })" />
        <ui-select [label]="'Afficher' | t" [options]="orderOptions()" [ngModel]="order()" (ngModelChange)="ctx.updateConfig({ order: $event })" />
        <ui-switch [ngModel]="autoplay()" (ngModelChange)="ctx.updateConfig({ autoplay: $event })">{{ 'Défilement automatique' | t }}</ui-switch>
      </div>
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: auto 1fr; gap: .5rem; block-size: 100%; min-block-size: 0; }
    .caption { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
    .carousel { --ui-carousel-min-slide: 7.5rem; --ui-carousel-gap: .75rem; min-block-size: 0; }
    .card { display: grid; gap: .2rem; color: inherit; text-decoration: none; }
    .card:hover .title, .card:focus-visible .title { text-decoration: underline; }
    .card img, .noposter { inline-size: 100%; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .4rem; background: var(--ui-color-surface-muted, #222); }
    .noposter { display: grid; place-items: center; font-size: 2rem; }
    .title { font-size: .85rem; font-weight: 600; line-height: 1.2; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .meta { font-size: .75rem; color: var(--ui-color-text-muted); }
    .settings { display: grid; gap: 1rem; }
  `,
})
export class MediaWidget {
  protected readonly ctx = injectUiWidgetContext<MediaWidgetConfig>();
  protected readonly i18n = inject(I18n);
  private readonly http = inject(HttpClient);
  private readonly t = this.i18n.scope(DOMAIN);

  protected readonly kind = computed<MediaWidgetConfig['kind']>(() => this.ctx.config().kind ?? 'all');
  protected readonly order = computed<MediaWidgetConfig['order']>(() => this.ctx.config().order ?? 'added');
  protected readonly autoplay = computed(() => this.ctx.config().autoplay ?? false);
  protected readonly caption = computed(() => `${this.t(ORDER_LABELS[this.order()])} · ${this.t(KIND_LABELS[this.kind()])}`);
  protected readonly kindOptions = computed<UiSelectOption<string>[]>(() =>
    (Object.keys(KIND_LABELS) as MediaWidgetConfig['kind'][]).map((k) => ({ value: k, label: this.t(KIND_LABELS[k]) })),
  );
  protected readonly orderOptions = computed<UiSelectOption<string>[]>(() =>
    (Object.keys(ORDER_LABELS) as MediaWidgetConfig['order'][]).map((o) => ({ value: o, label: this.t(ORDER_LABELS[o]) })),
  );

  protected readonly items = rxResource({
    params: () => ({ kind: this.kind(), order: this.order() }),
    stream: ({ params }) => this.http.get<{ items: MediaSummary[] }>('/api/ext/imperium.media/widget', { params }).pipe(map((r) => r.items)),
  });

  protected asset(url: string | null): string | null {
    return assetUrl(url);
  }
}
