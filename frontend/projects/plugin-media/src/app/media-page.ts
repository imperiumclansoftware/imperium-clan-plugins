import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { rxResource, takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { UiAlert, UiButton, UiDialog, UiLoader, UiSelect, UiTab, UiTabs, UiTextField } from 'ic-angular-uikit';
import { I18n, TmdbClient, TmdbResult, TranslatePipe } from 'icc-sdk';
import { Subject, debounceTime, distinctUntilChanged } from 'rxjs';
import { DOMAIN, MediaApi, MediaDetail, MediaKind, MediaSummary } from './api';
import { ItemForm, errorMessage } from './item-form';
import { AssetPipe } from './asset';

interface Listing {
  readonly items: readonly MediaSummary[];
  readonly page: number;
  readonly pages: number;
  readonly total: number;
}

const EMPTY: Listing = { items: [], page: 0, pages: 1, total: 0 };
const KIND_BY_TAB: readonly MediaKind[] = ['movie', 'tv'];

/** Accueil du plugin : fiches de films et de séries, recherche, import depuis TMDB et création manuelle. */
@Component({
  selector: 'media-page',
  imports: [AssetPipe, FormsModule, NgTemplateOutlet, RouterLink, TranslatePipe, UiAlert, UiButton, UiDialog, UiLoader, UiSelect, UiTab, UiTabs, UiTextField, ItemForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <header class="head">
      <h1>{{ 'Médias' | t }}</h1>
      <ui-text-field class="search" [label]="'Rechercher une fiche' | t" type="search" prefixIcon="lucide:search" clearable
                     [ngModel]="query()" (ngModelChange)="search($event)" />
      @if (status.value()?.canEdit) {
        <div class="actions">
          <button uiButton icon="lucide:download" [disabled]="!status.value()?.tmdbConfigured" (click)="openImport()">{{ 'Ajouter depuis TMDB' | t }}</button>
          <button uiButton variant="outline" icon="lucide:plus" (click)="creating.set(true)">{{ 'Fiche manuelle' | t }}</button>
        </div>
      }
    </header>

    @if (status.value(); as s) {
      @if (s.canEdit && !s.tmdbConfigured) {
        <ui-alert tone="warning" [title]="'TMDB n’est pas configuré' | t">
          {{ 'Un administrateur doit renseigner le jeton d’accès du plugin TMDB (Administration › Plugins › TMDB › Réglages).' | t }}
        </ui-alert>
      }
    }
    @if (error(); as e) {
      <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">{{ e }}</ui-alert>
    }

    <ui-tabs [ariaLabel]="'Médias' | t" [selectedIndex]="tab()" (selectedIndexChange)="selectTab($event)">
      <ui-tab [label]="tabLabel('movie')" icon="lucide:film">
        <ng-container *ngTemplateOutlet="list" />
      </ui-tab>
      <ui-tab [label]="tabLabel('tv')" icon="media:tv">
        <ng-container *ngTemplateOutlet="list" />
      </ui-tab>
    </ui-tabs>

    <ng-template #list>
      <ul class="grid">
        @for (item of listing().items; track item.id) {
          <li>
            <a class="card" [routerLink]="[item.id]">
              @if (item.posterUrl) {
                <img [src]="item.posterUrl | asset" alt="" loading="lazy" width="185" height="278" />
              } @else {
                <span class="noposter" aria-hidden="true">🎬</span>
              }
              <strong class="title">{{ item.title }}</strong>
              <span class="meta">{{ item.year ?? '—' }}@if (item.genres?.length) { · {{ item.genres!.slice(0, 2).join(', ') }} }</span>
            </a>
          </li>
        }
      </ul>
      @if (loading()) {
        <ui-loader [label]="'Chargement…' | t" />
      } @else if (listing().items.length === 0) {
        <p class="muted">
          @if (query().trim()) {
            {{ 'Aucune fiche ne correspond à « {query} ».' | t: { query: query().trim() } }}
          } @else {
            {{ 'Aucune fiche pour le moment.' | t }}
            @if (status.value()?.canEdit) { {{ 'Ajoutez-en depuis TMDB ou saisissez-les à la main.' | t }} }
          }
        </p>
      } @else if (listing().page < listing().pages) {
        <button uiButton variant="outline" (click)="load(listing().page + 1)">{{ 'Charger plus' | t }}</button>
      }
    </ng-template>

    <ui-dialog [title]="'Ajouter depuis TMDB' | t" size="lg" [open]="importing()" (closed)="importing.set(false)">
      @if (importing()) {
        <div class="import-head">
          <ui-select name="importKind" [label]="'Type' | t" [options]="kindOptions" [ngModel]="importKind()" (ngModelChange)="importKind.set($event); searchTmdb()" />
          <ui-text-field class="search" name="importQuery" type="search" [label]="'Titre' | t" prefixIcon="lucide:search" clearable
                         [ngModel]="importQuery()" (ngModelChange)="importQuery.set($event ?? ''); tmdbQueries.next($event ?? '')" />
        </div>
        @if (searchingTmdb()) {
          <ui-loader [label]="'Recherche…' | t" />
        } @else if (importQuery().trim().length >= 2 && tmdbResults().length === 0) {
          <p class="muted">{{ 'Aucun résultat sur TMDB.' | t }}</p>
        }
        <ul class="results">
          @for (r of tmdbResults(); track r.id) {
            <li>
              @if (tmdb.imageUrl(r.poster_path ?? null, 'w92'); as src) {
                <img [src]="src" alt="" loading="lazy" width="46" height="69" />
              } @else {
                <span class="noposter small" aria-hidden="true">🎬</span>
              }
              <span class="work">
                <strong>{{ titleOf(r) }}</strong>
                <span class="meta">{{ (r.release_date ?? r.first_air_date ?? '').slice(0, 4) || '—' }}@if (originalOf(r); as o) { · {{ o }} }</span>
              </span>
              @if (existing()[importKind() + ':' + r.id]; as known) {
                <a uiButton size="sm" variant="ghost" [routerLink]="[known.id]" (click)="importing.set(false)">{{ 'Ouvrir la fiche' | t }}</a>
              } @else {
                <button uiButton size="sm" icon="lucide:download" [loading]="importingId() === r.id" [disabled]="importingId() !== null" (click)="import(r)">{{ 'Importer' | t }}</button>
              }
            </li>
          }
        </ul>
        @if (importError(); as e) {
          <ui-alert tone="danger">{{ e }}</ui-alert>
        }
      }
    </ui-dialog>

    <media-item-form [open]="creating()" [initialKind]="kind()" (closed)="creating.set(false)" (saved)="created($event)" />

    @if (tmdbStatus.value(); as s) {
      <p class="attribution">{{ s.attribution }} <strong>TMDB</strong></p>
    }
  `,
  styles: `
    .head { display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; justify-content: space-between; margin-block-end: 1rem; }
    .head h1 { margin: 0; }
    .search { flex: 1 1 18rem; max-inline-size: 26rem; }
    .actions { display: flex; flex-wrap: wrap; gap: .5rem; }
    .grid { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: 1.25rem 1rem; grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr)); }
    .card { display: grid; gap: .3rem; color: inherit; text-decoration: none; min-inline-size: 0; }
    .card:hover .title, .card:focus-visible .title { text-decoration: underline; }
    img, .noposter { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .5rem; background: var(--ui-color-surface-muted, #222); }
    .noposter { display: grid; place-items: center; font-size: 2.5rem; }
    .title { line-height: 1.2; }
    .meta { font-size: .8rem; color: var(--ui-color-text-muted); }
    .muted { color: var(--ui-color-text-muted); }
    .import-head { display: flex; flex-wrap: wrap; gap: .75rem; align-items: end; margin-block-end: .75rem; }
    .results { list-style: none; margin: 0; padding: 0; display: grid; gap: .5rem; max-block-size: 60vh; overflow: auto; }
    .results li { display: grid; grid-template-columns: 46px 1fr auto; gap: .75rem; align-items: center; }
    .results img, .noposter.small { inline-size: 46px; font-size: 1.2rem; }
    .work { display: grid; min-inline-size: 0; }
    .attribution { margin-block-start: 2rem; font-size: .75rem; color: var(--ui-color-text-muted); }
  `,
})
export class MediaPage {
  private readonly api = inject(MediaApi);
  private readonly router = inject(Router);
  private readonly t = inject(I18n).scope(DOMAIN);
  protected readonly tmdb = inject(TmdbClient);
  private readonly queries = new Subject<string>();
  protected readonly tmdbQueries = new Subject<string>();

  protected readonly status = rxResource({ stream: () => this.api.status() });
  protected readonly tmdbStatus = rxResource({ stream: () => this.tmdb.status() });

  protected readonly tab = signal(0);
  protected readonly kind = computed(() => KIND_BY_TAB[this.tab()] ?? 'movie');
  protected readonly query = signal('');
  protected readonly listing = signal<Listing>(EMPTY);
  protected readonly loading = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly creating = signal(false);

  protected readonly importing = signal(false);
  protected readonly importKind = signal<MediaKind>('movie');
  protected readonly importQuery = signal('');
  protected readonly tmdbResults = signal<readonly TmdbResult[]>([]);
  protected readonly searchingTmdb = signal(false);
  protected readonly existing = signal<Record<string, MediaSummary>>({});
  protected readonly importingId = signal<number | null>(null);
  protected readonly importError = signal<string | null>(null);

  protected readonly kindOptions = [
    { value: 'movie' as MediaKind, label: this.t('Film') },
    { value: 'tv' as MediaKind, label: this.t('Série TV') },
  ];

  constructor() {
    const destroyRef = inject(DestroyRef);
    this.queries.pipe(debounceTime(300), distinctUntilChanged(), takeUntilDestroyed(destroyRef)).subscribe(() => this.load(1));
    this.tmdbQueries.pipe(debounceTime(400), distinctUntilChanged(), takeUntilDestroyed(destroyRef)).subscribe(() => this.searchTmdb());
    this.load(1);
  }

  protected titleOf(r: TmdbResult): string {
    return r.title ?? r.name ?? '';
  }

  /** Titre original quand il diffère du titre traduit. */
  protected originalOf(r: TmdbResult): string | null {
    const original = typeof r.original_title === 'string' ? r.original_title : typeof r['original_name'] === 'string' ? r['original_name'] : null;
    return original && original !== this.titleOf(r) ? original : null;
  }

  protected tabLabel(kind: MediaKind): string {
    const label = kind === 'movie' ? this.t('Films') : this.t('Séries TV');
    return this.kind() === kind && this.listing().total > 0 ? `${label} (${this.listing().total})` : label;
  }

  protected selectTab(index: number): void {
    this.tab.set(index);
    this.load(1);
  }

  protected search(value: string | null): void {
    this.query.set(value ?? '');
    this.queries.next((value ?? '').trim());
  }

  protected load(page: number): void {
    const kind = this.kind();
    const query = this.query().trim();
    if (page === 1) this.listing.set(EMPTY);
    this.loading.set(true);
    this.api.list(kind, query, page).subscribe({
      next: (result) => {
        if (kind !== this.kind() || query !== this.query().trim()) return; // réponse périmée
        const known = new Set(page === 1 ? [] : this.listing().items.map((i) => i.id));
        this.listing.set({
          items: [...(page === 1 ? [] : this.listing().items), ...result.items.filter((i) => !known.has(i.id))],
          page: result.page,
          pages: result.pages,
          total: result.total,
        });
        this.loading.set(false);
      },
      error: (e: unknown) => {
        this.error.set(errorMessage(e, this.t('Le service Médias est indisponible pour le moment.')));
        this.loading.set(false);
      },
    });
  }

  protected openImport(): void {
    this.importKind.set(this.kind());
    this.importError.set(null);
    this.importing.set(true);
    if (this.importQuery().trim().length >= 2) this.searchTmdb();
  }

  protected searchTmdb(): void {
    const query = this.importQuery().trim();
    const kind = this.importKind();
    this.importError.set(null);
    if (query.length < 2) {
      this.tmdbResults.set([]);
      return;
    }
    this.searchingTmdb.set(true);
    this.tmdb.search(kind, query).subscribe({
      next: (page) => {
        if (query !== this.importQuery().trim() || kind !== this.importKind()) return;
        const results = page.results.slice(0, 20);
        this.tmdbResults.set(results);
        this.searchingTmdb.set(false);
        this.api.lookup(results.map((r) => ({ kind, tmdbId: r.id }))).subscribe({ next: (found) => this.existing.set(found), error: () => this.existing.set({}) });
      },
      error: (e: unknown) => {
        this.searchingTmdb.set(false);
        this.importError.set(errorMessage(e, this.t('La recherche TMDB a échoué.')));
      },
    });
  }

  protected import(result: TmdbResult): void {
    this.importingId.set(result.id);
    this.importError.set(null);
    this.api.import(this.importKind(), result.id).subscribe({
      next: (item) => {
        this.importingId.set(null);
        this.importing.set(false);
        void this.router.navigateByUrl(item.url);
      },
      error: (e: unknown) => {
        this.importingId.set(null);
        this.importError.set(errorMessage(e, this.t('Import impossible pour le moment.')));
      },
    });
  }

  protected created(item: MediaDetail): void {
    this.creating.set(false);
    void this.router.navigateByUrl(item.url);
  }
}
