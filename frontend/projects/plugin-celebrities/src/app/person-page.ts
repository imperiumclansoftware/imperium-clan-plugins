import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, input, linkedSignal, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { Router, RouterLink } from '@angular/router';
import { UiAlert, UiBadge, UiButton, UiLoader } from 'ic-angular-uikit';
import { I18n, TmdbClient, TranslatePipe, i18nKey } from 'icc-sdk';
import { CelebrityDetail, CelebritiesApi, Credit, DEPARTMENTS, DOMAIN, SheetsApi, apiError } from './api';

type CreditFilter = 'all' | 'movie' | 'tv';
const PAGE = 40;

/** Fiche d'une personnalité : biographie, dates, photos et filmographie. Paramètre de route :id. */
@Component({
  selector: 'celeb-person-page',
  imports: [RouterLink, TranslatePipe, UiAlert, UiBadge, UiButton, UiLoader],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <p><a uiButton variant="ghost" size="sm" icon="celeb:arrow-left" routerLink="/p/imperium.celebrities">{{ 'Toutes les célébrités' | t }}</a></p>

    @if (person.error(); as e) {
      <ui-alert tone="danger">{{ message(e) }}</ui-alert>
    } @else if (current(); as p) {
      <article class="person">
        <div class="portrait">
          @if (tmdb.imageUrl(p.profilePath, 'w342'); as src) {
            <img [src]="src" [alt]="p.name" width="342" height="513" />
          } @else {
            <span class="nophoto" aria-hidden="true">👤</span>
          }
        </div>

        <div class="identity">
          <h1>{{ p.name }}</h1>
          <div class="badges">
            @if (department(p.department); as dep) {
              <ui-badge tone="primary" pill>{{ dep | t }}</ui-badge>
            }
            @if (p.deathday) {
              <ui-badge tone="neutral" pill>{{ 'Décédé(e)' | t }}</ui-badge>
            }
          </div>
          <button uiButton [variant]="p.followed ? 'primary' : 'outline'" icon="fa:star" [loading]="busy()" [disabled]="busy()"
                  [attr.aria-pressed]="p.followed" (click)="toggle(p)">
            {{ (p.followed ? 'Suivie — ne plus suivre' : 'Suivre') | t }}
          </button>
          @if (sheet.value()?.[p.id]; as existing) {
            <a uiButton variant="outline" icon="fa:user" [routerLink]="existing.url">{{ 'Voir la fiche' | t }}</a>
          } @else if (sheetStatus.value()?.canEdit) {
            <button uiButton variant="outline" icon="fa:plus" [loading]="creating()" [disabled]="creating()" (click)="createSheet(p.id)">{{ 'Créer la fiche' | t }}</button>
          }
          @if (error(); as e) {
            <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">{{ e }}</ui-alert>
          }

          <dl class="facts">
            @if (p.birthday) {
              <dt>{{ 'Naissance' | t }}</dt>
              <dd>
                {{ date(p.birthday) }}
                @if (!p.deathday && age(p.birthday); as years) { ({{ '{age} ans' | t: { age: years } }}) }
                @if (p.placeOfBirth) { · {{ p.placeOfBirth }} }
              </dd>
            }
            @if (p.deathday) {
              <dt>{{ 'Décès' | t }}</dt>
              <dd>{{ date(p.deathday) }} @if (p.birthday && age(p.birthday, p.deathday); as years) { ({{ '{age} ans' | t: { age: years } }}) }</dd>
            }
            @if (p.alsoKnownAs.length > 0) {
              <dt>{{ 'Autres noms' | t }}</dt>
              <dd>{{ p.alsoKnownAs.join(', ') }}</dd>
            }
            <dt>{{ 'Filmographie' | t }}</dt>
            <dd>{{ '{count} films et séries' | t: { count: p.creditCount } }}</dd>
          </dl>

          <p class="links">
            <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="'https://www.themoviedb.org/person/' + p.id" target="_blank" rel="noopener noreferrer">TMDB</a>
            @if (p.imdbId) {
              <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="'https://www.imdb.com/name/' + p.imdbId + '/'" target="_blank" rel="noopener noreferrer">IMDb</a>
            }
          </p>
        </div>
      </article>

      <section>
        <h2>{{ 'Biographie' | t }}</h2>
        @if (p.biography) {
          <p class="bio">{{ p.biography }}</p>
        } @else {
          <p class="muted">{{ 'Aucune biographie n’est disponible dans votre langue sur TMDB.' | t }}</p>
        }
      </section>

      @if (p.photos.length > 1) {
        <section>
          <h2>{{ 'Photos' | t }}</h2>
          <ul class="photos">
            @for (photo of p.photos; track photo) {
              <li><img [src]="tmdb.imageUrl(photo, 'w185')" alt="" loading="lazy" width="185" height="278" /></li>
            }
          </ul>
        </section>
      }

      <section>
        <header class="filmo-head">
          <h2>{{ 'Filmographie' | t }}</h2>
          <div class="filters" role="group" [attr.aria-label]="'Filtrer la filmographie' | t">
            @for (f of filters; track f.value) {
              <button uiButton size="sm" [variant]="filter() === f.value ? 'primary' : 'ghost'" [attr.aria-pressed]="filter() === f.value"
                      (click)="filter.set(f.value); limit.set(PAGE)">{{ f.label | t }}</button>
            }
          </div>
        </header>
        <ul class="credits">
          @for (c of visibleCredits(); track c.mediaType + c.id) {
            <li>
              <span class="year">{{ c.date ? c.date.slice(0, 4) : '—' }}</span>
              @if (tmdb.imageUrl(c.posterPath, 'w92'); as src) {
                <img [src]="src" alt="" loading="lazy" width="46" height="69" />
              } @else {
                <span class="noposter" aria-hidden="true">🎬</span>
              }
              <span class="work">
                <a [href]="'https://www.themoviedb.org/' + c.mediaType + '/' + c.id" target="_blank" rel="noopener noreferrer">{{ c.title }}</a>
                <small class="muted">
                  {{ kind(c) | t }}@if (c.roles.length > 0) { · {{ c.roles.join(', ') }} }
                  @if (c.vote && c.votes >= 20) { · ★ {{ i18n.number(c.vote, { maximumFractionDigits: 1 }) }} }
                </small>
              </span>
            </li>
          } @empty {
            <li class="muted">{{ 'Aucune œuvre.' | t }}</li>
          }
        </ul>
        @if (filteredCredits().length > limit()) {
          <button uiButton variant="outline" (click)="limit.set(limit() + 200)">
            {{ 'Tout afficher ({count})' | t: { count: filteredCredits().length } }}
          </button>
        }
      </section>

      @if (status.value(); as s) {
        <p class="attribution">{{ s.attribution }} <strong>TMDB</strong></p>
      }
    } @else {
      <ui-loader [label]="'Chargement…' | t" />
    }
  `,
  styles: `
    .person { display: grid; grid-template-columns: minmax(0, 14rem) minmax(0, 1fr); gap: 1.5rem; align-items: start; }
    @media (max-width: 40rem) { .person { grid-template-columns: minmax(0, 1fr); } .portrait { max-inline-size: 12rem; } }
    .portrait img, .nophoto { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .75rem; background: var(--ui-color-surface-muted, #222); }
    .nophoto { display: grid; place-items: center; font-size: 4rem; }
    .identity { display: grid; gap: .75rem; justify-items: start; min-inline-size: 0; }
    .identity h1 { margin: 0; }
    .badges { display: flex; flex-wrap: wrap; gap: .35rem; }
    .facts { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: .35rem 1rem; margin: 0; }
    .facts dt { color: var(--ui-color-text-muted); }
    .facts dd { margin: 0; }
    .links { display: flex; flex-wrap: wrap; gap: .5rem; margin: 0; }
    .bio { white-space: pre-line; max-inline-size: 75ch; line-height: 1.6; }
    .photos { list-style: none; margin: 0; padding: 0 0 .5rem; display: grid; grid-auto-flow: column; grid-auto-columns: 8rem; gap: .75rem; overflow-x: auto; overscroll-behavior-inline: contain; }
    .photos img { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .5rem; }
    .filmo-head { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; justify-content: space-between; }
    .filters { display: flex; flex-wrap: wrap; gap: .25rem; }
    .credits { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: .5rem; }
    .credits li { display: grid; grid-template-columns: 3rem 2.9rem minmax(0, 1fr); gap: .75rem; align-items: center; }
    .credits img, .noposter { inline-size: 2.9rem; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .25rem; background: var(--ui-color-surface-muted, #222); }
    .noposter { display: grid; place-items: center; }
    .year { font-variant-numeric: tabular-nums; color: var(--ui-color-text-muted); }
    .work { display: grid; min-inline-size: 0; }
    .muted { color: var(--ui-color-text-muted); }
    .attribution { margin-block-start: 2rem; font-size: .75rem; color: var(--ui-color-text-muted); }
  `,
})
export class PersonPage {
  private readonly api = inject(CelebritiesApi);
  protected readonly tmdb = inject(TmdbClient);
  protected readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);
  protected readonly PAGE = PAGE;

  /** Paramètre de route :id (withComponentInputBinding de l'hôte). */
  readonly id = input.required<string>();

  protected readonly status = rxResource({ stream: () => this.tmdb.status() });
  protected readonly person = rxResource({
    params: () => (/^[1-9]\d{0,8}$/.test(this.id()) ? Number(this.id()) : 0),
    stream: ({ params }) => this.api.person(params),
  });
  private readonly sheets = inject(SheetsApi);
  private readonly router = inject(Router);
  protected readonly sheetStatus = rxResource({ stream: () => this.sheets.status() });
  /** Fiche locale existante pour cette personne. */
  protected readonly sheet = rxResource({
    params: () => (/^[1-9]\d{0,8}$/.test(this.id()) ? Number(this.id()) : 0),
    stream: ({ params }) => this.sheets.byTmdb(params > 0 ? [params] : []),
  });
  protected readonly creating = signal(false);

  /** Fiche affichée, mise à jour localement après Suivre / Ne plus suivre. */
  protected readonly current = linkedSignal<CelebrityDetail | undefined>(() => this.person.value());

  protected readonly busy = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly filter = signal<CreditFilter>('all');
  protected readonly limit = signal(PAGE);
  protected readonly filters: readonly { value: CreditFilter; label: string }[] = [
    { value: 'all', label: i18nKey('Tout') },
    { value: 'movie', label: i18nKey('Films') },
    { value: 'tv', label: i18nKey('Séries') },
  ];

  protected readonly filteredCredits = computed<readonly Credit[]>(() => {
    const credits = this.current()?.credits ?? [];
    const filter = this.filter();
    return filter === 'all' ? credits : credits.filter((c) => c.mediaType === filter);
  });
  protected readonly visibleCredits = computed(() => this.filteredCredits().slice(0, this.limit()));

  protected kind(credit: Credit): string {
    return credit.mediaType === 'tv' ? i18nKey('Série') : i18nKey('Film');
  }

  protected department(code: string): string | null {
    return DEPARTMENTS[code] ?? null;
  }

  /** Crée la fiche locale de la personne (données fusionnées des sources) puis l'ouvre. */
  protected createSheet(tmdbId: number): void {
    this.creating.set(true);
    this.sheets.import({ tmdbId }).subscribe({
      next: (sheet) => {
        this.creating.set(false);
        void this.router.navigateByUrl(sheet.url, { state: { mediaQueued: sheet.mediaQueued === true } });
      },
      error: (e: unknown) => {
        this.creating.set(false);
        this.error.set(apiError(e, this.t('Création impossible pour le moment.')));
      },
    });
  }

  /** Date ISO (AAAA-MM-JJ) lue à midi : pas de décalage d'un jour selon le fuseau. */
  protected date(value: string): string {
    return this.i18n.date(`${value}T12:00:00`, 'date');
  }

  protected age(birthday: string, until?: string | null): number | null {
    const [by, bm, bd] = birthday.split('-').map(Number);
    const end = until ? new Date(`${until}T12:00:00`) : new Date();
    let years = end.getFullYear() - by;
    if (end.getMonth() + 1 < bm || (end.getMonth() + 1 === bm && end.getDate() < bd)) years--;
    return years >= 0 && years < 130 ? years : null;
  }

  protected toggle(person: CelebrityDetail): void {
    const followed = !person.followed;
    this.busy.set(true);
    (followed ? this.api.follow(person.id) : this.api.unfollow(person.id)).subscribe({
      next: () => {
        this.current.set({ ...person, followed });
        this.busy.set(false);
      },
      error: (e: unknown) => {
        this.error.set(this.message(e));
        this.busy.set(false);
      },
    });
  }

  protected message(error: unknown): string {
    if (error instanceof HttpErrorResponse && error.status === 404) {
      return this.t('Cette personnalité est introuvable sur TMDB.');
    }
    const body: unknown = error instanceof HttpErrorResponse ? error.error : null;
    return typeof body === 'object' && body !== null && typeof (body as { error?: unknown }).error === 'string'
      ? (body as { error: string }).error
      : this.t('Le service des célébrités est indisponible pour le moment.');
  }
}
