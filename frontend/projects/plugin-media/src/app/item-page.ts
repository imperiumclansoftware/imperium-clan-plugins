import { ChangeDetectionStrategy, Component, computed, inject, input, linkedSignal, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { Router, RouterLink } from '@angular/router';
import { UiAlert, UiBadge, UiButton, UiDialog, UiDialogFooter, UiLoader, UiTab, UiTabContent, UiTabs } from 'ic-angular-uikit';
import { I18n, IccDatePipe, IccPlugins, TmdbClient, TranslatePipe } from 'icc-sdk';
import { of } from 'rxjs';
import { CastMember, CelebrityLink, CrewMember, DEPARTMENTS, DOMAIN, JOB_LABELS, KEY_JOBS, KINDS, MediaApi, MediaDetail } from './api';
import { MediaFilesTab } from './media-files';
import { ItemForm, errorMessage } from './item-form';
import { AssetPipe } from './asset';

const CAST_STEP = 18;
const CELEBRITIES = 'imperium.celebrities';

/**
 * Fiche d'un film ou d'une série : informations, puis onglets Médias (images TMDB locales, vidéos), Distribution et
 * Équipe technique (liées aux fiches Célébrités), gestion. Paramètre :id.
 */
@Component({
  selector: 'media-item-page',
  imports: [AssetPipe, IccDatePipe, RouterLink, TranslatePipe, UiAlert, UiBadge, UiButton, UiDialog, UiDialogFooter, UiLoader, UiTab, UiTabContent, UiTabs, ItemForm, MediaFilesTab],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <p><a uiButton variant="ghost" size="sm" icon="media:arrow-left" routerLink="..">{{ 'Tous les médias' | t }}</a></p>

    @if (item.error(); as e) {
      <ui-alert tone="danger">{{ message(e) }}</ui-alert>
    } @else if (current(); as m) {
      @if (m.backdropUrl) {
        <div class="backdrop" aria-hidden="true"><img [src]="m.backdropUrl | asset" alt="" /></div>
      }
      <article class="item">
        <div class="poster">
          @if (m.posterUrl) {
            <img [src]="m.posterUrl | asset" [alt]="'Affiche de {title}' | t: { title: m.title }" width="342" height="513" />
          } @else {
            <span class="noposter" aria-hidden="true">🎬</span>
          }
        </div>

        <div class="identity">
          <h1>{{ m.title }} @if (m.year) { <span class="year">({{ m.year }})</span> }</h1>
          @if (m.originalTitle && m.originalTitle !== m.title) {
            <p class="original">{{ m.originalTitle }}</p>
          }
          @if (m.tagline) {
            <p class="tagline">{{ m.tagline }}</p>
          }
          <div class="badges">
            <ui-badge tone="primary" pill [icon]="m.kind === 'tv' ? 'media:tv' : 'fa:film'">{{ kinds[m.kind] | t }}</ui-badge>
            @for (g of m.genres; track g) {
              <ui-badge tone="neutral" pill>{{ g }}</ui-badge>
            }
            @if (m.vote !== null) {
              <ui-badge tone="neutral" pill icon="fa:star">{{ m.vote.toFixed(1) }}/10</ui-badge>
            }
          </div>

          <dl class="facts">
            @if (m.releaseDate) {
              <dt>{{ (m.kind === 'tv' ? 'Première diffusion' : 'Date de sortie') | t }}</dt>
              <dd>{{ date(m.releaseDate) }}</dd>
            }
            @if (m.endDate) {
              <dt>{{ 'Dernière diffusion' | t }}</dt>
              <dd>{{ date(m.endDate) }}</dd>
            }
            @if (m.runtime) {
              <dt>{{ (m.kind === 'tv' ? 'Durée d’un épisode' : 'Durée') | t }}</dt>
              <dd>{{ duration(m.runtime) }}</dd>
            }
            @if (m.seasons !== null) {
              <dt>{{ 'Saisons' | t }}</dt>
              <dd>{{ '{seasons} saisons, {episodes} épisodes' | t: { seasons: m.seasons, episodes: m.episodes ?? 0 } }}</dd>
            }
            @if (m.status) {
              <dt>{{ 'Statut' | t }}</dt>
              <dd>{{ m.status }}</dd>
            }
            @for (group of crewGroups(); track group.label) {
              <dt>{{ group.label | t }}</dt>
              <dd>
                @for (c of group.people; track c.name; let last = $last) {
                  @if (personLink(c); as link) { <a [routerLink]="link">{{ c.name }}</a> } @else { {{ c.name }} }@if (!last) {, }
                }
              </dd>
            }
            @if (m.countries.length > 0) {
              <dt>{{ 'Pays' | t }}</dt>
              <dd>{{ m.countries.join(', ') }}</dd>
            }
            @if (m.companies.length > 0) {
              <dt>{{ 'Production' | t }}</dt>
              <dd>{{ m.companies.join(', ') }}</dd>
            }
          </dl>

          <p class="links">
            @if (m.tmdbId) {
              <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="'https://www.themoviedb.org/' + m.kind + '/' + m.tmdbId" target="_blank" rel="noopener noreferrer">TMDB</a>
            }
            @if (m.imdbId) {
              <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="'https://www.imdb.com/title/' + m.imdbId + '/'" target="_blank" rel="noopener noreferrer">IMDb</a>
            }
          </p>

          @if (status.value()?.canEdit) {
            <div class="manage">
              <button uiButton variant="outline" size="sm" icon="fa:pencil" (click)="editing.set(true)">{{ 'Modifier' | t }}</button>
              @if (m.tmdbId) {
                <button uiButton variant="outline" size="sm" icon="fa:rotate" [loading]="busy() === 'refresh'" [disabled]="busy() !== null" (click)="refresh(false)">
                  {{ 'Actualiser depuis TMDB' | t }}
                </button>
              }
              <button uiButton variant="ghost" size="sm" icon="fa:trash-can" [disabled]="busy() !== null" (click)="confirmDelete.set(true)">{{ 'Supprimer' | t }}</button>
            </div>
            @if (m.tmdbId && m.lockedFields.length > 0) {
              <p class="locked">
                <ui-badge tone="warning" pill icon="media:lock">{{ 'Modifié à la main' | t }}</ui-badge>
                {{ '{count} champs ne sont plus actualisés depuis TMDB.' | t: { count: m.lockedFields.length } }}
                <button uiButton variant="ghost" size="sm" icon="media:lock-open" [disabled]="busy() !== null" [loading]="busy() === 'reset'" (click)="refresh(true)">
                  {{ 'Revenir aux données de TMDB' | t }}
                </button>
              </p>
            }
            @if (m.syncedAt) {
              <p class="muted small">{{ 'Actualisée le {date}' | t: { date: (m.syncedAt | iccDate: 'short') } }}</p>
            }
          }
          @if (error(); as e) {
            <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">{{ e }}</ui-alert>
          }
        </div>
      </article>

      <section>
        <h2>{{ 'Synopsis' | t }}</h2>
        @if (m.overview) {
          <p class="overview">{{ m.overview }}</p>
        } @else {
          <p class="muted">{{ 'Aucun synopsis.' | t }}</p>
        }
      </section>

      <ui-tabs class="tabs" [ariaLabel]="'Contenu de la fiche' | t" [(selectedIndex)]="tab">
        <ui-tab [label]="'Médias' | t" icon="media:images">
          <ng-template uiTabContent>
            <media-files [itemId]="m.id" />
          </ng-template>
        </ui-tab>

        <ui-tab [label]="('Distribution ({count})' | t: { count: m.cast.length })" icon="fa:users">
          <ng-template uiTabContent>
            @if (m.cast.length > 0) {
              <ul class="cast">
                @for (c of m.cast.slice(0, castLimit()); track $index) {
                  <li>
                    @let link = personLink(c);
                    <a class="person" [class.static]="!link" [routerLink]="link" [attr.tabindex]="link ? null : -1">
                      @if (tmdb.imageUrl(c.profilePath, 'w185'); as src) {
                        <img [src]="src" alt="" loading="lazy" width="185" height="278" />
                      } @else {
                        <span class="nophoto" aria-hidden="true">👤</span>
                      }
                      <strong>{{ c.name }}</strong>
                    </a>
                    @if (c.character) { <span class="meta">{{ c.character }}</span> }
                    @if (c.episodes) { <span class="meta">{{ '{count} épisodes' | t: { count: c.episodes } }}</span> }
                    @if (c.tmdbId && celebrities()[c.tmdbId]) {
                      <ui-badge tone="primary" pill icon="fa:star">{{ 'Fiche' | t }}</ui-badge>
                    }
                  </li>
                }
              </ul>
              @if (m.cast.length > castLimit()) {
                <button uiButton variant="outline" (click)="castLimit.set(castLimit() + castStep)">{{ 'Voir plus' | t }}</button>
              }
            } @else {
              <p class="muted">{{ 'Aucune distribution connue.' | t }}</p>
            }
          </ng-template>
        </ui-tab>

        <ui-tab [label]="('Équipe technique ({count})' | t: { count: m.crew.length })" icon="media:wrench">
          <ng-template uiTabContent>
            @for (dep of departments(); track dep.code) {
              <section class="department">
                <h3>{{ dep.label | t }} <small class="muted">({{ dep.people.length }})</small></h3>
                <ul class="crew">
                  @for (c of dep.people; track $index) {
                    <li>
                      @let link = personLink(c);
                      <a class="member" [class.static]="!link" [routerLink]="link" [attr.tabindex]="link ? null : -1">
                        @if (tmdb.imageUrl(c.profilePath, 'w92'); as src) {
                          <img [src]="src" alt="" loading="lazy" width="48" height="48" />
                        } @else {
                          <span class="avatar" aria-hidden="true">{{ initials(c.name) }}</span>
                        }
                        <span class="who">
                          <strong>{{ c.name }}</strong>
                          <span class="meta">{{ jobLabel(c.job) | t }}@if (c.episodes) { · {{ '{count} épisodes' | t: { count: c.episodes } }} }</span>
                        </span>
                      </a>
                    </li>
                  }
                </ul>
              </section>
            } @empty {
              <p class="muted">{{ 'Aucune équipe technique connue.' | t }}</p>
            }
          </ng-template>
        </ui-tab>
      </ui-tabs>

      <media-item-form [open]="editing()" [item]="m" (closed)="editing.set(false)" (saved)="saved($event)" />

      <ui-dialog [title]="'Supprimer la fiche ?' | t" size="sm" [open]="confirmDelete()" (closed)="confirmDelete.set(false)">
        <p>{{ 'La fiche « {title} » et toutes ses images seront supprimées. Les fiches de célébrités n’y seront plus rattachées.' | t: { title: m.title } }}</p>
        <footer uiDialogFooter>
          <button uiButton variant="ghost" (click)="confirmDelete.set(false)">{{ 'Annuler' | t }}</button>
          <button uiButton variant="danger" [loading]="busy() === 'delete'" [disabled]="busy() !== null" (click)="remove(m)">{{ 'Supprimer' | t }}</button>
        </footer>
      </ui-dialog>

      @if (m.tmdbId) {
        <p class="attribution">{{ 'Données et images : TMDB. Ce produit utilise l’API TMDB mais n’est ni approuvé ni certifié par TMDB.' | t }}</p>
      }
    } @else {
      <ui-loader [label]="'Chargement…' | t" />
    }
  `,
  styles: `
    .backdrop { position: relative; block-size: 14rem; margin: -1rem -1rem 1rem; overflow: hidden; border-radius: .5rem; }
    .backdrop img { inline-size: 100%; block-size: 100%; object-fit: cover; opacity: .45; mask-image: linear-gradient(to bottom, #000 40%, transparent); }
    .item { display: grid; gap: 1.5rem; grid-template-columns: minmax(10rem, 16rem) 1fr; align-items: start; }
    @media (max-width: 40rem) { .item { grid-template-columns: 1fr; } .poster { max-inline-size: 14rem; } }
    .poster img, .noposter { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .5rem; background: var(--ui-color-surface-muted, #222); }
    .noposter, .nophoto { display: grid; place-items: center; font-size: 3rem; }
    h1 { margin: 0; }
    .year { font-weight: normal; color: var(--ui-color-text-muted); }
    .original { margin: .25rem 0 0; color: var(--ui-color-text-muted); }
    .tagline { margin: .5rem 0 0; font-style: italic; }
    .badges { display: flex; flex-wrap: wrap; gap: .4rem; margin: .75rem 0; }
    .facts { display: grid; grid-template-columns: max-content 1fr; gap: .35rem 1rem; margin: 1rem 0; }
    .facts dt { color: var(--ui-color-text-muted); }
    .facts dd { margin: 0; }
    .links, .manage { display: flex; flex-wrap: wrap; gap: .5rem; }
    .locked { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; font-size: .9rem; }
    .overview { white-space: pre-line; max-inline-size: 70ch; }
    .cast { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(8rem, 1fr)); }
    .cast li { display: grid; gap: .25rem; align-content: start; justify-items: start; min-inline-size: 0; }
    .person { display: grid; gap: .25rem; color: inherit; text-decoration: none; inline-size: 100%; }
    .person.static { pointer-events: none; }
    .person:not(.static):hover strong { text-decoration: underline; }
    .person img, .nophoto { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .5rem; background: var(--ui-color-surface-muted, #222); }
    .meta { font-size: .8rem; color: var(--ui-color-text-muted); }
    .tabs { display: block; margin-block-start: 1.5rem; }
    .department h3 { margin: 1.25rem 0 .5rem; }
    .crew { list-style: none; margin: 0; padding: 0; display: grid; gap: .5rem 1rem; grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr)); }
    .member { display: flex; gap: .6rem; align-items: center; color: inherit; text-decoration: none; min-inline-size: 0; }
    .member.static { pointer-events: none; }
    .member:not(.static):hover strong { text-decoration: underline; }
    .member img, .avatar { flex: none; inline-size: 3rem; block-size: 3rem; border-radius: 50%; object-fit: cover; background: var(--ui-color-surface-muted, #222); }
    .avatar { display: grid; place-items: center; font-size: .85rem; color: var(--ui-color-text-muted); }
    .who { display: grid; min-inline-size: 0; }
    .who strong, .who .meta { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .muted { color: var(--ui-color-text-muted); }
    .small { font-size: .8rem; }
    .attribution { margin-block-start: 2rem; font-size: .75rem; color: var(--ui-color-text-muted); }
  `,
})
export class ItemPage {
  private readonly api = inject(MediaApi);
  private readonly router = inject(Router);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);
  protected readonly tmdb = inject(TmdbClient);
  /** Le plugin Célébrités est facultatif : la distribution renvoie vers ses fiches seulement s'il est actif. */
  private readonly hasCelebrities = inject(IccPlugins).has(CELEBRITIES);

  readonly id = input.required<string>();

  protected readonly kinds = KINDS;
  protected readonly castStep = CAST_STEP;
  protected readonly status = rxResource({ stream: () => this.api.status() });
  protected readonly item = rxResource({ params: () => this.id(), stream: ({ params }) => this.api.item(params) });
  protected readonly current = linkedSignal<MediaDetail | undefined>(() => this.item.value());

  /** Fiches Célébrités existantes, par identifiant TMDB de la personne. */
  protected readonly celebrityLinks = rxResource({
    params: () => (this.hasCelebrities() ? this.tmdbPeople() : null),
    stream: ({ params }) => (params === null ? of<Record<string, CelebrityLink>>({}) : this.api.celebrities(params)),
  });
  protected readonly celebrities = computed<Record<string, CelebrityLink>>(() => this.celebrityLinks.value() ?? {});

  protected readonly castLimit = signal(CAST_STEP);
  protected readonly tab = signal(0);
  protected readonly editing = signal(false);
  protected readonly confirmDelete = signal(false);
  protected readonly busy = signal<'refresh' | 'reset' | 'delete' | null>(null);
  protected readonly error = signal<string | null>(null);

  /** Postes clés résumés en tête de fiche (une personne une seule fois par poste). */
  protected readonly crewGroups = computed(() => {
    const crew = this.current()?.crew ?? [];
    return KEY_JOBS.map((g) => ({
      label: g.label,
      people: crew.filter((c, i) => g.jobs.includes(c.job) && crew.findIndex((o) => o.name === c.name && g.jobs.includes(o.job)) === i).slice(0, 6),
    })).filter((g) => g.people.length > 0);
  });

  /** Équipe technique par département (ordre de DEPARTMENTS, puis les autres). */
  protected readonly departments = computed(() => {
    const crew = this.current()?.crew ?? [];
    const order = Object.keys(DEPARTMENTS);
    const codes = [...new Set(crew.map((c) => c.department || (KEY_JOBS.some((g) => g.jobs.includes(c.job)) ? 'Directing' : 'Crew')))];
    codes.sort((a, b) => (order.indexOf(a) + 1 || 99) - (order.indexOf(b) + 1 || 99));
    return codes.map((code) => ({
      code,
      label: DEPARTMENTS[code] ?? code,
      people: crew.filter((c) => (c.department || (KEY_JOBS.some((g) => g.jobs.includes(c.job)) ? 'Directing' : 'Crew')) === code),
    }));
  });

  private readonly tmdbPeople = computed(() => {
    const m = this.current();
    if (!m) return [];
    const ids = [...m.cast, ...m.crew].map((p) => p.tmdbId).filter((id): id is number => id !== null);
    return [...new Set(ids)];
  });

  /** Fiche Célébrités de la personne, sinon sa page TMDB dans le plugin Célébrités ; null si le plugin est absent. */
  protected personLink(person: CastMember | CrewMember): string | null {
    if (!this.hasCelebrities() || person.tmdbId === null) return null;
    return this.celebrities()[person.tmdbId]?.url ?? `/p/${CELEBRITIES}/tmdb/${person.tmdbId}`;
  }

  protected jobLabel(job: string): string {
    return JOB_LABELS[job] ?? job;
  }

  protected initials(name: string): string {
    return name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]?.toUpperCase() ?? '').join('');
  }

  protected date(value: string): string {
    return this.i18n.date(`${value}T12:00:00`, 'date');
  }

  protected duration(minutes: number): string {
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return h > 0 ? this.t('{h} h {m} min', { h, m: String(m).padStart(2, '0') }) : this.t('{m} min', { m });
  }

  protected saved(item: MediaDetail): void {
    this.editing.set(false);
    this.current.set(item);
  }

  protected refresh(reset: boolean): void {
    const m = this.current();
    if (!m) return;
    this.busy.set(reset ? 'reset' : 'refresh');
    this.api.refresh(m.id, reset).subscribe({
      next: (item) => {
        this.busy.set(null);
        this.current.set(item);
      },
      error: (e: unknown) => {
        this.busy.set(null);
        this.error.set(errorMessage(e, this.t('Actualisation impossible pour le moment.')));
      },
    });
  }

  protected remove(m: MediaDetail): void {
    this.busy.set('delete');
    this.api.remove(m.id).subscribe({
      next: () => {
        this.busy.set(null);
        this.confirmDelete.set(false);
        void this.router.navigateByUrl('/p/imperium.media');
      },
      error: (e: unknown) => {
        this.busy.set(null);
        this.confirmDelete.set(false);
        this.error.set(errorMessage(e, this.t('Suppression impossible pour le moment.')));
      },
    });
  }

  protected message(error: unknown): string {
    return errorMessage(error, this.t('Fiche introuvable.'));
  }
}
