import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { rxResource, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import {
  UiCarousel,
  UiCarouselSlide,
  UiSelect,
  UiSelectOption,
  UiSwitch,
  UiTextField,
  UiWidgetBack,
  UiWidgetFront,
  UiWidgetSettings,
  injectUiWidgetContext,
} from 'ic-angular-uikit';
import { I18n, TmdbClient, TmdbPage, TmdbResult, TranslatePipe, i18nKey, provideI18nDomain } from 'icc-sdk';
import { EMPTY, catchError, debounceTime, distinctUntilChanged, of, switchMap } from 'rxjs';

/** Réglages du widget, enregistrés avec la disposition du tableau de bord. */
interface TrendingConfig {
  media: 'all' | 'movie' | 'tv';
  window: 'day' | 'week';
  autoplay: boolean;
}

const DOMAIN = 'imperium.tmdb';
const MEDIA_LABELS: Record<TrendingConfig['media'], string> = {
  all: i18nKey('Films et séries'),
  movie: i18nKey('Films'),
  tv: i18nKey('Séries'),
};
const WINDOW_LABELS: Record<TrendingConfig['window'], string> = {
  day: i18nKey('Du jour'),
  week: i18nKey('De la semaine'),
};

/**
 * Widget « Tendances TMDB » : carrousel d'affiches des films et séries du moment (recto), recherche rapide (verso).
 * Données et images servies par l'instance (plugin de service imperium.tmdb) ; mention d'attribution TMDB.
 */
@Component({
  selector: 'tmdb-trending-widget',
  imports: [FormsModule, TranslatePipe, UiCarousel, UiCarouselSlide, UiWidgetFront, UiWidgetBack, UiWidgetSettings, UiSelect, UiSwitch, UiTextField],
  providers: [provideI18nDomain(DOMAIN)],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        @if (status.value(); as s) {
          @if (!s.configured) {
            <p class="muted">{{ 'Le service TMDB n’est pas encore configuré : un administrateur doit renseigner le jeton d’accès (Administration › Plugins › TMDB › Réglages).' | t }}</p>
          } @else if (trending.error()) {
            <p class="muted">{{ errorText(trending.error()) }}</p>
          } @else if (trending.value(); as page) {
            <p class="caption">{{ caption() }}</p>
            <ui-carousel class="carousel" [ariaLabel]="caption()" [slidesPerView]="20" [autoplay]="autoplay() ? 6000 : 0"
                         [previousLabel]="'Précédent' | t" [nextLabel]="'Suivant' | t" [pauseLabel]="'Pause' | t" [playLabel]="'Lecture' | t">
              @for (item of page.results; track item.id) {
                <ui-carousel-slide [label]="titleOf(item)">
                  <a class="card" [href]="tmdbUrl(item)" target="_blank" rel="noopener noreferrer" [attr.aria-label]="'{title} sur TMDB (nouvel onglet)' | t: { title: titleOf(item) }">
                    @if (tmdb.imageUrl(item.poster_path, 'w185'); as src) {
                      <img [src]="src" alt="" loading="lazy" width="185" height="278" />
                    } @else {
                      <span class="noposter" aria-hidden="true">🎬</span>
                    }
                    <span class="title">{{ titleOf(item) }}</span>
                    <span class="meta">{{ yearOf(item) }}@if (item.vote_average) { · ★ {{ i18n.number(item.vote_average, { maximumFractionDigits: 1 }) }} }</span>
                  </a>
                </ui-carousel-slide>
              }
            </ui-carousel>
          } @else {
            <p class="muted">{{ 'Chargement…' | t }}</p>
          }
          <p class="attribution">{{ s.attribution }} <strong>TMDB</strong></p>
        }
      </div>
    </ng-template>

    <ng-template uiWidgetBack>
      <div class="widget">
        <ui-text-field [label]="'Rechercher un film ou une série' | t" type="search" prefixIcon="fa:magnifying-glass" clearable
                       [ngModel]="query()" (ngModelChange)="query.set($event)" />
        @if (results(); as page) {
          <ul class="results">
            @for (item of page.results.slice(0, 8); track item.id) {
              <li><a [href]="tmdbUrl(item)" target="_blank" rel="noopener noreferrer">{{ titleOf(item) }}</a> <span class="meta">{{ yearOf(item) }}</span></li>
            } @empty {
              <li class="muted">{{ 'Aucun résultat.' | t }}</li>
            }
          </ul>
        }
      </div>
    </ng-template>

    <ng-template uiWidgetSettings>
      <div class="settings">
        <ui-select [label]="'Contenus' | t" [options]="mediaOptions()" [ngModel]="media()" (ngModelChange)="ctx.updateConfig({ media: $event })" />
        <ui-select [label]="'Période' | t" [options]="windowOptions()" [ngModel]="window()" (ngModelChange)="ctx.updateConfig({ window: $event })" />
        <ui-switch [ngModel]="autoplay()" (ngModelChange)="ctx.updateConfig({ autoplay: $event })">{{ 'Défilement automatique' | t }}</ui-switch>
      </div>
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: auto 1fr auto; gap: .5rem; block-size: 100%; min-block-size: 0; }
    .caption { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    .carousel { --ui-carousel-min-slide: 7.5rem; --ui-carousel-gap: .75rem; min-block-size: 0; }
    .card { display: grid; gap: .2rem; color: inherit; text-decoration: none; }
    .card:hover .title, .card:focus-visible .title { text-decoration: underline; }
    .card img, .noposter { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .4rem; background: var(--ui-color-surface-muted, #222); }
    .noposter { display: grid; place-items: center; font-size: 2rem; }
    .title { font-size: .85rem; font-weight: 600; line-height: 1.2; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .meta { font-size: .75rem; color: var(--ui-color-text-muted); }
    .attribution { margin: 0; font-size: .7rem; color: var(--ui-color-text-muted); }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
    .results { list-style: none; margin: 0; padding: 0; display: grid; gap: .35rem; overflow-y: auto; }
    .results a { color: inherit; }
    .settings { display: grid; gap: 1rem; }
  `,
})
export class TmdbTrendingWidget {
  protected readonly ctx = injectUiWidgetContext<TrendingConfig>();
  protected readonly tmdb = inject(TmdbClient);
  protected readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);

  /** Réglages effectifs (valeurs par défaut tant que le membre n'a rien choisi). */
  protected readonly media = computed<TrendingConfig['media']>(() => this.ctx.config().media ?? 'all');
  protected readonly window = computed<TrendingConfig['window']>(() => this.ctx.config().window ?? 'week');
  protected readonly autoplay = computed(() => this.ctx.config().autoplay ?? false);

  protected readonly status = rxResource({ stream: () => this.tmdb.status() });
  protected readonly trending = rxResource({
    params: () => (this.status.value()?.configured ? { media: this.media(), window: this.window() } : undefined),
    stream: ({ params }) => this.tmdb.trending(params.media, params.window),
  });

  protected readonly query = signal('');
  protected readonly results = toSignal(
    toObservable(this.query).pipe(
      debounceTime(350),
      distinctUntilChanged(),
      switchMap((q) => (q.trim().length < 2 ? of(null) : this.tmdb.search(this.media() === 'tv' ? 'tv' : 'movie', q.trim()).pipe(catchError(() => EMPTY)))),
    ),
    { initialValue: null as TmdbPage<TmdbResult> | null },
  );

  protected readonly caption = computed(() => {
    return this.t('Tendances {window} · {media}', { window: this.t(WINDOW_LABELS[this.window()]).toLowerCase(), media: this.t(MEDIA_LABELS[this.media()]) });
  });
  protected readonly mediaOptions = computed<UiSelectOption<string>[]>(() =>
    (Object.keys(MEDIA_LABELS) as TrendingConfig['media'][]).map((m) => ({ value: m, label: this.t(MEDIA_LABELS[m]) })),
  );
  protected readonly windowOptions = computed<UiSelectOption<string>[]>(() =>
    (Object.keys(WINDOW_LABELS) as TrendingConfig['window'][]).map((w) => ({ value: w, label: this.t(WINDOW_LABELS[w]) })),
  );

  protected titleOf(item: TmdbResult): string {
    return item.title ?? item.name ?? '';
  }

  protected yearOf(item: TmdbResult): string {
    return (item.release_date ?? item.first_air_date ?? '').slice(0, 4);
  }

  /** Fiche sur themoviedb.org (identifiant numérique et type validés : pas d'URL arbitraire). */
  protected tmdbUrl(item: TmdbResult): string {
    const media = item.media_type === 'tv' || (!item.media_type && this.media() === 'tv') || (!item.title && item.name) ? 'tv' : 'movie';
    return `https://www.themoviedb.org/${media}/${Number(item.id)}`;
  }

  protected errorText(error: unknown): string {
    const body: unknown = error instanceof HttpErrorResponse ? error.error : null;
    return typeof body === 'object' && body !== null && typeof (body as { error?: unknown }).error === 'string'
      ? (body as { error: string }).error
      : this.t('TMDB est injoignable pour le moment.');
  }
}
