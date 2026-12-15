import { ChangeDetectionStrategy, Component, computed, effect, inject, input, linkedSignal, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { Location } from '@angular/common';
import { Router, RouterLink } from '@angular/router';
import { UiAlert, UiBadge, UiButton, UiButtonGroup, UiDialog, UiDialogFooter, UiLoader, UiTab, UiTabContent, UiTabs } from 'ic-angular-uikit';
import { I18n, IccCurrencyPipe, IccDatePipe, TmdbClient, TranslatePipe, i18nKey } from 'icc-sdk';
import { DEPARTMENTS, DOMAIN, GENDERS, PLATFORMS, SOURCE_LABELS, Sheet, SheetCredit, SheetsApi, SourceName, apiError } from './api';
import { Gallery } from './gallery';
import { SheetForm } from './sheet-form';
import { CreditCard } from './credit-card';
import { AssetPipe } from './asset';

const PAGE = 48;
const BROWSABLE: ReadonlySet<string> = new Set(['instagram', 'facebook', 'tiktok', 'youtube']);

/**
 * Fiche locale d'une célébrité : identité, réseaux, sources, puis onglets Biographie, Galerie, Films et Séries TV
 * (cartes liées aux fiches Médias).
 */
@Component({
  selector: 'celeb-sheet-page',
  imports: [AssetPipe, IccCurrencyPipe, IccDatePipe, RouterLink, TranslatePipe, UiAlert, UiBadge, UiButton, UiButtonGroup, UiDialog, UiDialogFooter, UiLoader, UiTab, UiTabContent, UiTabs, CreditCard, Gallery, SheetForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <p><a uiButton variant="ghost" size="sm" icon="celeb:arrow-left" routerLink="/p/imperium.celebrities">{{ 'Toutes les célébrités' | t }}</a></p>
    @if (mediaQueued()) {
      <ui-alert tone="info" dismissible (dismissed)="mediaQueued.set(false)">
        {{ 'Les fiches Médias de sa filmographie sont créées en arrière-plan : elles apparaissent peu à peu dans les onglets Films et Séries TV.' | t }}
      </ui-alert>
    }

    @if (sheet.error(); as e) {
      <ui-alert tone="danger">{{ message(e) }}</ui-alert>
    } @else if (current(); as c) {
      <article class="sheet">
        <div class="portrait">
          @if (c.portraitUrl) {
            <img [src]="c.portraitUrl | asset" [alt]="c.name" />
          } @else {
            <span class="nophoto" aria-hidden="true">👤</span>
          }
        </div>

        <div class="identity">
          <h1>{{ c.name }}</h1>
          @if (c.birthName && c.birthName !== c.name) {
            <p class="muted">{{ 'Né(e) {name}' | t: { name: c.birthName } }}</p>
          }
          <div class="badges">
            @for (o of c.occupations.slice(0, 4); track o) {
              <ui-badge tone="primary" pill>{{ o }}</ui-badge>
            } @empty {
              @if (department(c.department); as dep) { <ui-badge tone="primary" pill>{{ dep | t }}</ui-badge> }
            }
            @if (c.deathDate) {
              <ui-badge tone="neutral" pill>{{ 'Décédé(e)' | t }}</ui-badge>
            }
          </div>

          <dl class="facts">
            @if (c.birthDate || c.birthPlace) {
              <dt>{{ 'Naissance' | t }}</dt>
              <dd>
                @if (c.birthDate) { {{ date(c.birthDate) }} }
                @if (c.birthDate && !c.deathDate && age(c.birthDate); as years) { ({{ '{age} ans' | t: { age: years } }}) }
                @if (c.birthPlace) { @if (c.birthDate) { · } {{ c.birthPlace }} }
              </dd>
            }
            @if (c.deathDate) {
              <dt>{{ 'Décès' | t }}</dt>
              <dd>{{ date(c.deathDate) }} @if (c.birthDate && age(c.birthDate, c.deathDate); as years) { ({{ '{age} ans' | t: { age: years } }}) }</dd>
            }
            @if (c.gender) {
              <dt>{{ 'Genre' | t }}</dt>
              <dd>{{ genders[c.gender] | t }}</dd>
            }
            @if (c.nationalities.length > 0) {
              <dt>{{ 'Nationalité' | t }}</dt>
              <dd>{{ c.nationalities.join(', ') }}</dd>
            }
            @if (c.occupations.length > 4) {
              <dt>{{ 'Métiers' | t }}</dt>
              <dd>{{ c.occupations.join(', ') }}</dd>
            }
            @if (c.heightCm) {
              <dt>{{ 'Taille' | t }}</dt>
              <dd>{{ height(c.heightCm) }}</dd>
            }
            @if (c.netWorthUsd) {
              <dt>{{ 'Fortune estimée' | t }}</dt>
              <dd>{{ c.netWorthUsd | iccCurrency: 'USD' }} <small class="muted">(API Ninjas)</small></dd>
            }
            @if (c.alsoKnownAs.length > 0) {
              <dt>{{ 'Autres noms' | t }}</dt>
              <dd>{{ c.alsoKnownAs.join(', ') }}</dd>
            }
            @if (c.website) {
              <dt>{{ 'Site officiel' | t }}</dt>
              <dd><a [href]="c.website" target="_blank" rel="noopener noreferrer">{{ host(c.website) }}</a></dd>
            }
          </dl>

          @if (c.socials.length > 0) {
            <ul class="socials" [attr.aria-label]="'Réseaux sociaux' | t">
              @for (s of c.socials; track s.platform + s.handle) {
                <li>
                  <ui-button-group size="sm" [ariaLabel]="platform(s.platform) | t">
                    <a uiButton variant="outline" icon="fa:arrow-up-right-from-square" [href]="s.url" target="_blank" rel="noopener noreferrer">
                      {{ platform(s.platform) | t }} · {{ s.handle }}
                    </a>
                    @if (canBrowse() && browsable(s.platform)) {
                      <a uiButton variant="outline" icon="fa:download" routerLink="/p/imperium.downloader"
                         [queryParams]="{ view: 'browse', platform: s.platform, account: s.url || '@' + s.handle }"
                         [attr.aria-label]="'Parcourir le compte {platform} dans Téléchargements' | t: { platform: platform(s.platform) | t }"
                         [attr.title]="'Parcourir dans Téléchargements' | t"></a>
                    }
                  </ui-button-group>
                </li>
              }
            </ul>
          }

          <p class="links">
            @if (c.tmdbId) {
              <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="'https://www.themoviedb.org/person/' + c.tmdbId" target="_blank" rel="noopener noreferrer">TMDB</a>
            }
            @if (c.imdbId) {
              <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="'https://www.imdb.com/name/' + c.imdbId + '/'" target="_blank" rel="noopener noreferrer">IMDb</a>
            }
            @if (c.wikidataId) {
              <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="'https://www.wikidata.org/wiki/' + c.wikidataId" target="_blank" rel="noopener noreferrer">Wikidata</a>
            }
            @if (c.wikipediaUrl) {
              <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="c.wikipediaUrl" target="_blank" rel="noopener noreferrer">Wikipédia</a>
            }
          </p>

          @if (canEdit()) {
            <div class="manage">
              <button uiButton variant="outline" size="sm" icon="fa:pencil" (click)="editing.set(true)">{{ 'Modifier' | t }}</button>
              @if (c.tmdbId || c.wikidataId) {
                <button uiButton variant="outline" size="sm" icon="fa:rotate" [loading]="busy() === 'refresh'" [disabled]="busy() !== null" (click)="refresh(false)">
                  {{ 'Actualiser depuis les sources' | t }}
                </button>
              }
              <button uiButton variant="ghost" size="sm" icon="fa:trash-can" [disabled]="busy() !== null" (click)="confirmDelete.set(true)">{{ 'Supprimer' | t }}</button>
            </div>
            @if ((c.tmdbId || c.wikidataId) && c.lockedFields.length > 0) {
              <p class="locked">
                <ui-badge tone="warning" pill icon="celeb:lock">{{ 'Modifiée à la main' | t }}</ui-badge>
                {{ '{count} champs ne sont plus actualisés depuis les sources.' | t: { count: c.lockedFields.length } }}
                <button uiButton variant="ghost" size="sm" icon="celeb:lock-open" [disabled]="busy() !== null" [loading]="busy() === 'reset'" (click)="refresh(true)">
                  {{ 'Revenir aux données des sources' | t }}
                </button>
              </p>
            }
          }
          @if (sourceStates().length > 0) {
            <p class="sources">
              @for (s of sourceStates(); track s.name) {
                <ui-badge [tone]="s.state.status === 'ok' ? 'success' : s.state.status === 'error' ? 'danger' : 'neutral'" pill
                          [attr.title]="s.state.message ?? null">{{ s.label }} : {{ sourceStatus(s.state.status) | t }}</ui-badge>
              }
              @if (c.syncedAt) { <small class="muted">{{ 'Actualisée le {date}' | t: { date: (c.syncedAt | iccDate: 'short') } }}</small> }
            </p>
          }
          @if (error(); as e) {
            <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">{{ e }}</ui-alert>
          }
        </div>
      </article>

      <ui-tabs class="tabs" [ariaLabel]="'Contenu de la fiche' | t" [(selectedIndex)]="tab">
        <ui-tab [label]="'Biographie' | t" icon="fa:user">
          <ng-template uiTabContent>
            @if (c.biography) {
              <p class="bio">{{ c.biography }}</p>
              @if (c.biographySource === 'wikipedia') {
                <p class="credit">{{ 'Extrait de Wikipédia, sous licence CC BY-SA.' | t }} @if (c.wikipediaUrl) { <a [href]="c.wikipediaUrl" target="_blank" rel="noopener noreferrer">{{ 'Lire l’article' | t }}</a> }</p>
              } @else if (c.biographySource === 'tmdb') {
                <p class="credit">{{ 'Source : TMDB.' | t }}</p>
              }
            } @else {
              <p class="muted">{{ 'Aucune biographie.' | t }}</p>
            }
          </ng-template>
        </ui-tab>

        <ui-tab [label]="('Galerie ({count})' | t: { count: c.imageCount })" icon="celeb:images">
          <ng-template uiTabContent>
            <celeb-gallery [sheet]="c" [status]="status.value()" [canEdit]="canEdit()" (portraitChange)="reloadSheet()" />
          </ng-template>
        </ui-tab>

        @for (kind of kinds; track kind.value) {
          <ui-tab [label]="(kind.label | t) + ' (' + creditsOf(kind.value).length + ')'" [icon]="kind.icon">
            <ng-template uiTabContent>
              @if (credits.isLoading() && !credits.hasValue()) {
                <ui-loader [label]="'Chargement…' | t" />
              } @else {
                @if (status.value()?.media && !canCreateMedia()) {
                  <p class="muted small">{{ 'Les œuvres sans fiche Médias renvoient vers TMDB.' | t }}</p>
                }
                @if (canCreateMedia() && canEdit() && missingMedia() > 0 && !mediaQueued()) {
                  <p class="media-bulk">
                    <button uiButton variant="outline" size="sm" icon="fa:plus" [loading]="creatingMedia()" (click)="createMedia(c)">
                      {{ 'Créer les fiches Médias manquantes ({count})' | t: { count: missingMedia() } }}
                    </button>
                    <span class="muted small">{{ 'Films et séries TV, en arrière-plan.' | t }}</span>
                  </p>
                }
                <ul class="works">
                  @for (cr of creditsOf(kind.value).slice(0, limit()); track cr.id) {
                    <li>
                      <celeb-credit-card [credit]="cr" [canCreate]="canCreateMedia()" [busy]="adding() === cr.id"
                                         [removable]="cr.source === 'manual' && canEdit()" (open)="openWork($event)" (remove)="removeCredit($event)" />
                    </li>
                  } @empty {
                    <li class="muted">{{ 'Aucune œuvre.' | t }}</li>
                  }
                </ul>
                @if (creditsOf(kind.value).length > limit()) {
                  <button uiButton variant="outline" (click)="limit.set(limit() + PAGE * 4)">{{ 'Voir plus ({count})' | t: { count: creditsOf(kind.value).length - limit() } }}</button>
                }
              }
            </ng-template>
          </ui-tab>
        }
      </ui-tabs>

      <celeb-sheet-form [open]="editing()" [sheet]="c" (closed)="editing.set(false)" (saved)="saved($event)" />

      <ui-dialog [title]="'Supprimer la fiche ?' | t" size="sm" [open]="confirmDelete()" (closed)="confirmDelete.set(false)">
        <p>{{ 'La fiche « {name} », sa galerie ({count} images) et sa filmographie seront supprimées.' | t: { name: c.name, count: c.imageCount } }}</p>
        <footer uiDialogFooter>
          <button uiButton variant="ghost" (click)="confirmDelete.set(false)">{{ 'Annuler' | t }}</button>
          <button uiButton variant="danger" [loading]="busy() === 'delete'" [disabled]="busy() !== null" (click)="remove(c)">{{ 'Supprimer' | t }}</button>
        </footer>
      </ui-dialog>
    } @else {
      <ui-loader [label]="'Chargement…' | t" />
    }
  `,
  styles: `
    .sheet { display: grid; grid-template-columns: minmax(0, 15rem) minmax(0, 1fr); gap: 1.5rem; align-items: start; }
    @media (max-width: 40rem) { .sheet { grid-template-columns: minmax(0, 1fr); } .portrait { max-inline-size: 12rem; } }
    .portrait img, .nophoto { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .75rem; background: var(--ui-color-surface-muted, #222); }
    .nophoto { display: grid; place-items: center; font-size: 4rem; }
    .identity { display: grid; gap: .75rem; justify-items: start; min-inline-size: 0; }
    .identity h1 { margin: 0; }
    .identity > p { margin: 0; }
    .badges, .links, .manage, .sources, .locked { display: flex; flex-wrap: wrap; gap: .4rem; align-items: center; }
    .facts { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: .35rem 1rem; margin: 0; }
    .facts dt { color: var(--ui-color-text-muted); }
    .facts dd { margin: 0; overflow-wrap: anywhere; }
    .socials { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: .4rem; }
    .bio { white-space: pre-line; max-inline-size: 75ch; line-height: 1.6; }
    .credit { font-size: .8rem; color: var(--ui-color-text-muted); }
    .media-bulk { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-block: 0 .75rem; }
    .tabs { display: block; margin-block-start: 1.5rem; }
    .works { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: 1.25rem 1rem; grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr)); }
    .works > li { min-inline-size: 0; }
    .small { font-size: .85rem; }
    .muted { color: var(--ui-color-text-muted); }
  `,
})
export class SheetPage {
  private readonly api = inject(SheetsApi);
  private readonly router = inject(Router);
  protected readonly tmdb = inject(TmdbClient);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);
  protected readonly PAGE = PAGE;

  /** Paramètre de route :id (UUID de la fiche ; un identifiant TMDB numérique renvoie vers la page TMDB). */
  readonly id = input.required<string>();

  protected readonly genders = GENDERS;
  protected readonly status = rxResource({ stream: () => this.api.status() });
  /** Fiche tout juste créée depuis TMDB : les fiches Médias de la filmographie sont créées en tâche de fond. */
  protected readonly mediaQueued = signal((inject(Location).getState() as { mediaQueued?: unknown } | null)?.mediaQueued === true);
  protected readonly sheet = rxResource({
    params: () => (/^[0-9a-f-]{36}$/.test(this.id()) ? this.id() : null),
    stream: ({ params }) => this.api.get(params ?? 'invalid'),
  });
  protected readonly current = linkedSignal<Sheet | undefined>(() => this.sheet.value());
  protected readonly credits = rxResource({
    params: () => this.current()?.id,
    stream: ({ params }) => this.api.credits(params),
  });
  protected readonly canEdit = computed(() => this.status.value()?.canEdit ?? false);

  protected readonly editing = signal(false);
  protected readonly confirmDelete = signal(false);
  protected readonly busy = signal<'refresh' | 'reset' | 'delete' | null>(null);
  protected readonly adding = signal<string | null>(null);
  protected readonly creatingMedia = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly tab = signal(0);
  protected readonly limit = signal(PAGE);
  protected readonly kinds: readonly { value: 'movie' | 'tv'; label: string; icon: string }[] = [
    { value: 'movie', label: i18nKey('Films'), icon: 'fa:film' },
    { value: 'tv', label: i18nKey('Séries TV'), icon: 'celeb:tv' },
  ];
  /** Le plugin Téléchargements est installé et le membre peut télécharger : lien « Parcourir un compte ». */
  protected readonly canBrowse = computed(() => !!this.status.value()?.gallery.downloader);

  /** Le membre peut créer les fiches Médias manquantes en ouvrant une carte. */
  protected readonly canCreateMedia = computed(() => !!this.status.value()?.media && !!this.status.value()?.mediaEdit);

  protected readonly sourceStates = computed(() => {
    const sources = this.current()?.sources ?? {};
    return (Object.keys(SOURCE_LABELS) as SourceName[]).flatMap((name) => {
      const state = sources[name];
      return state ? [{ name, label: SOURCE_LABELS[name], state }] : [];
    });
  });
  /** Œuvres par type, les plus récentes d'abord (à venir, sans date, en tête). */
  private readonly sortedCredits = computed<readonly SheetCredit[]>(() =>
    [...(this.credits.value() ?? [])].sort((a, b) => (b.date ?? '9999').localeCompare(a.date ?? '9999') || a.title.localeCompare(b.title)),
  );
  /** Œuvres TMDB de la filmographie sans fiche Médias. */
  protected readonly missingMedia = computed(() => (this.credits.value() ?? []).filter((c) => c.tmdbId !== null && c.media === null).length);
  private readonly movies = computed(() => this.sortedCredits().filter((c) => c.kind === 'movie'));
  private readonly shows = computed(() => this.sortedCredits().filter((c) => c.kind === 'tv'));

  constructor() {
    // Anciens liens /p/imperium.celebrities/{idTMDB} : page TMDB de la personne.
    effect(() => {
      const id = this.id();
      if (/^[1-9]\d{0,8}$/.test(id)) void this.router.navigate(['/p/imperium.celebrities/tmdb', id], { replaceUrl: true });
    });
    // Fiches Médias créées en arrière-plan : la filmographie est relue toutes les 10 s, 10 min au plus.
    effect((onCleanup) => {
      if (!this.mediaQueued()) return;
      let rounds = 0;
      const timer = setInterval(() => {
        if (++rounds > 60 || (this.credits.hasValue() && this.missingMedia() === 0)) {
          clearInterval(timer);
          return;
        }
        if (!this.credits.isLoading()) this.credits.reload();
      }, 10_000);
      onCleanup(() => clearInterval(timer));
    });
    // Nouvel onglet : on repart d'une liste courte.
    effect(() => {
      this.tab();
      this.limit.set(PAGE);
    });
  }

  protected creditsOf(kind: 'movie' | 'tv'): readonly SheetCredit[] {
    return kind === 'movie' ? this.movies() : this.shows();
  }

  protected department(code: string | null): string | null {
    return code ? (DEPARTMENTS[code] ?? null) : null;
  }

  protected platform(code: string): string {
    return PLATFORMS[code] ?? code;
  }

  /** Réseaux que « Parcourir un compte » du plugin Téléchargements sait lister. */
  protected browsable(platform: string): boolean {
    return BROWSABLE.has(platform);
  }

  protected sourceStatus(status: string): string {
    return status === 'ok' ? i18nKey('à jour') : status === 'missing' ? i18nKey('aucune donnée') : i18nKey('en échec');
  }

  /** Date complète, mois ou année seule (précision de Wikidata). */
  protected date(value: string): string {
    if (/^\d{4}$/.test(value)) return value;
    if (/^\d{4}-\d{2}$/.test(value)) return this.i18n.date(`${value}-15T12:00:00`, 'date').replace(/^\d{1,2}\s+/, '');
    return this.i18n.date(`${value}T12:00:00`, 'date');
  }

  protected age(birth: string, until?: string | null): number | null {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(birth)) return null;
    const [by, bm, bd] = birth.split('-').map(Number);
    const end = until && /^\d{4}-\d{2}-\d{2}$/.test(until) ? new Date(`${until}T12:00:00`) : until ? null : new Date();
    if (!end) return null;
    let years = end.getFullYear() - by;
    if (end.getMonth() + 1 < bm || (end.getMonth() + 1 === bm && end.getDate() < bd)) years--;
    return years >= 0 && years < 130 ? years : null;
  }

  protected height(cm: number): string {
    return `${this.i18n.number(cm / 100, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} m`;
  }

  protected host(url: string): string {
    try {
      return new URL(url).host.replace(/^www\./, '');
    } catch {
      return url;
    }
  }

  protected saved(sheet: Sheet): void {
    this.editing.set(false);
    this.current.set(sheet);
  }

  protected reloadSheet(): void {
    const id = this.current()?.id;
    if (!id) return;
    this.api.get(id).subscribe({ next: (sheet) => this.current.set(sheet), error: () => undefined });
  }

  protected refresh(reset: boolean): void {
    const c = this.current();
    if (!c) return;
    this.busy.set(reset ? 'reset' : 'refresh');
    this.api.refresh(c.id, reset).subscribe({
      next: (sheet) => {
        this.busy.set(null);
        this.current.set(sheet);
        this.credits.reload();
      },
      error: (e: unknown) => {
        this.busy.set(null);
        this.error.set(apiError(e, this.t('Actualisation impossible pour le moment.')));
      },
    });
  }

  protected remove(c: Sheet): void {
    this.busy.set('delete');
    this.api.remove(c.id).subscribe({
      next: () => {
        this.busy.set(null);
        this.confirmDelete.set(false);
        void this.router.navigateByUrl('/p/imperium.celebrities');
      },
      error: (e: unknown) => {
        this.busy.set(null);
        this.confirmDelete.set(false);
        this.error.set(apiError(e, this.t('Suppression impossible pour le moment.')));
      },
    });
  }

  /** Carte sans fiche Médias : la fiche est créée depuis TMDB, puis ouverte. */
  protected openWork(credit: SheetCredit): void {
    const c = this.current();
    if (!c || this.adding() !== null) return;
    this.adding.set(credit.id);
    this.api.creditToMedia(c.id, credit.id).subscribe({
      next: (media) => {
        this.adding.set(null);
        this.credits.update((list) => list?.map((x) => (x.kind === credit.kind && x.tmdbId === credit.tmdbId ? { ...x, media } : x)));
        void this.router.navigateByUrl(media.url);
      },
      error: (e: unknown) => {
        this.adding.set(null);
        this.error.set(apiError(e, this.t('Ajout aux Médias impossible pour le moment.')));
      },
    });
  }

  protected createMedia(c: Sheet): void {
    if (this.creatingMedia()) return;
    this.creatingMedia.set(true);
    this.api.createMedia(c.id).subscribe({
      next: ({ mediaQueued }) => {
        this.creatingMedia.set(false);
        if (mediaQueued) this.mediaQueued.set(true);
        else this.credits.reload();
      },
      error: (e: unknown) => {
        this.creatingMedia.set(false);
        this.error.set(apiError(e, this.t('Ajout aux Médias impossible pour le moment.')));
      },
    });
  }

  protected removeCredit(credit: SheetCredit): void {
    const c = this.current();
    if (!c) return;
    this.api.removeCredit(c.id, credit.id).subscribe({
      next: () => this.credits.update((list) => list?.filter((x) => x.id !== credit.id)),
      error: (e: unknown) => this.error.set(apiError(e, this.t('Action impossible pour le moment.'))),
    });
  }

  protected message(error: unknown): string {
    return apiError(error, this.t('Fiche introuvable.'));
  }
}
