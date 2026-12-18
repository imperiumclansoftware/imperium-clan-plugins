import { NgTemplateOutlet } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, rxResource } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { UiAlert, UiButton, UiLoader, UiTab, UiTabs, UiTextField } from 'ic-angular-uikit';
import { I18n, TmdbClient, TranslatePipe } from 'icc-sdk';
import { Subject, debounceTime, distinctUntilChanged } from 'rxjs';
import { Celebrity, CelebritiesApi, DOMAIN, SheetsApi } from './api';
import { NewSheetDialog } from './new-sheet-dialog';
import { SheetsTab } from './sheets-tab';
import { ImmichAlbumsDialog } from './immich-albums-dialog';
import { PersonCard } from './person-card';

/** Liste d'une source paginée (populaires ou recherche) : pages chargées à la suite (« Charger plus »). */
interface Listing {
  readonly items: readonly Celebrity[];
  readonly page: number;
  readonly totalPages: number;
}

const EMPTY: Listing = { items: [], page: 0, totalPages: 1 };

/** Accueil du plugin : fiches locales, découverte (populaires et recherche TMDB), célébrités suivies par le membre. */
@Component({
  selector: 'celeb-people-page',
  imports: [FormsModule, NgTemplateOutlet, TranslatePipe, UiAlert, UiButton, UiLoader, UiTab, UiTabs, UiTextField, PersonCard, SheetsTab, NewSheetDialog, ImmichAlbumsDialog],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <header class="head">
      <h1>{{ 'Célébrités' | t }}</h1>
    </header>

    @if (status.value(); as s) {
      @if (!s.configured) {
        <ui-alert tone="warning" [title]="'TMDB n’est pas configuré' | t">
          {{ 'Un administrateur doit renseigner le jeton d’accès du plugin TMDB (Administration › Plugins › TMDB › Réglages).' | t }}
        </ui-alert>
      }
    }
    @if (error(); as e) {
      <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">{{ e }}</ui-alert>
    }

    <ui-tabs [ariaLabel]="'Célébrités' | t" [(selectedIndex)]="tab">
      <ui-tab [label]="sheetsLabel()" icon="fa:users">
        <celeb-sheets-tab #sheetsTab [canEdit]="sheetStatus.value()?.canEdit ?? false" [immich]="sheetStatus.value()?.gallery?.immich ?? false"
                          (create)="creating.set(true)" (importAlbums)="importingAlbums.set(true)" (total)="sheetTotal.set($event)" />
      </ui-tab>
      <ui-tab [label]="'Découvrir' | t" icon="fa:magnifying-glass">
        <ui-text-field class="search" [label]="'Rechercher une personnalité sur TMDB' | t" type="search" prefixIcon="fa:magnifying-glass" clearable
                       [ngModel]="query()" (ngModelChange)="search($event)" />
        @if (searching()) {
          <section [attr.aria-label]="'Résultats de la recherche' | t">
            <ng-container *ngTemplateOutlet="grid; context: { $implicit: results().items }" />
            @if (loading()) {
              <ui-loader [label]="'Recherche…' | t" />
            } @else if (results().items.length === 0) {
              <p class="muted">{{ 'Aucune personnalité ne correspond à « {query} ».' | t: { query: query().trim() } }}</p>
            } @else if (results().page < results().totalPages) {
              <button uiButton variant="outline" (click)="more('search')">{{ 'Charger plus' | t }}</button>
            }
          </section>
        } @else {
          <p class="muted">{{ 'Les personnalités les plus consultées sur TMDB en ce moment.' | t }}</p>
          <ng-container *ngTemplateOutlet="grid; context: { $implicit: popular().items }" />
          @if (loading()) {
            <ui-loader [label]="'Chargement…' | t" />
          } @else if (popular().page < popular().totalPages) {
            <button uiButton variant="outline" (click)="more('popular')">{{ 'Charger plus' | t }}</button>
          }
        }
      </ui-tab>
      <ui-tab [label]="followsLabel()" icon="fa:heart">
        @if (follows.value(); as list) {
          @if (list.length === 0) {
            <p class="muted">{{ 'Vous ne suivez encore personne : utilisez le bouton « Suivre » d’une personnalité.' | t }}</p>
          }
          <ng-container *ngTemplateOutlet="grid; context: { $implicit: list }" />
        } @else {
          <ui-loader [label]="'Chargement…' | t" />
        }
      </ui-tab>
    </ui-tabs>

    @if (importingAlbums()) {
      <celeb-immich-albums-dialog (closed)="importingAlbums.set(false); sheetsTab.reload()" />
    }
    <celeb-new-sheet-dialog [open]="creating()" [wikipedia]="sheetStatus.value()?.sources?.wikipedia ?? false" (closed)="creating.set(false)" />

    <ng-template #grid let-items>
      <ul class="grid">
        @for (person of items; track person.id) {
          <li><celeb-person-card [person]="person" [busy]="pending().has(person.id)" (followToggle)="toggle($event)" /></li>
        }
      </ul>
    </ng-template>

    @if (status.value(); as s) {
      <p class="attribution">{{ s.attribution }} <strong>TMDB</strong></p>
    }
  `,
  styles: `
    .head { display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; justify-content: space-between; margin-block-end: 1rem; }
    .head h1 { margin: 0; }
    .search { display: block; max-inline-size: 26rem; margin-block: 1rem; }
    .grid { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: 1.25rem 1rem; grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr)); }
    .muted { color: var(--ui-color-text-muted); }
    .attribution { margin-block-start: 2rem; font-size: .75rem; color: var(--ui-color-text-muted); }
  `,
})
export class PeoplePage {
  private readonly api = inject(CelebritiesApi);
  private readonly t = inject(I18n).scope(DOMAIN);
  private readonly tmdb = inject(TmdbClient);
  private readonly queries = new Subject<string>();

  protected readonly status = rxResource({ stream: () => this.tmdb.status() });
  protected readonly follows = rxResource({ stream: () => this.api.follows() });
  private readonly sheets = inject(SheetsApi);
  protected readonly sheetStatus = rxResource({ stream: () => this.sheets.status() });
  protected readonly sheetTotal = signal<number | null>(null);
  protected readonly creating = signal(false);
  protected readonly importingAlbums = signal(false);
  protected readonly sheetsLabel = computed(() => {
    const count = this.sheetTotal();
    return count ? this.t('Fiches ({count})', { count }) : this.t('Fiches');
  });

  protected readonly tab = signal(0);
  protected readonly query = signal('');
  protected readonly popular = signal<Listing>(EMPTY);
  protected readonly results = signal<Listing>(EMPTY);
  protected readonly loading = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly pending = signal<ReadonlySet<number>>(new Set());

  protected readonly searching = computed(() => this.query().trim().length >= 2);
  protected readonly followsLabel = computed(() => {
    const count = this.follows.value()?.length;
    return count ? this.t('Suivies ({count})', { count }) : this.t('Suivies');
  });

  constructor() {
    this.queries.pipe(debounceTime(350), distinctUntilChanged(), takeUntilDestroyed(inject(DestroyRef))).subscribe((q) => {
      this.results.set(EMPTY);
      if (q.length >= 2) this.load('search', 1);
    });
    this.load('popular', 1);
  }

  protected search(value: string): void {
    this.query.set(value ?? '');
    this.queries.next((value ?? '').trim());
  }

  protected more(source: 'popular' | 'search'): void {
    this.load(source, (source === 'popular' ? this.popular() : this.results()).page + 1);
  }

  /** Suivre / ne plus suivre, mis à jour dans toutes les listes affichées. */
  protected toggle(person: Celebrity): void {
    const followed = !person.followed;
    this.pending.update((s) => new Set(s).add(person.id));
    (followed ? this.api.follow(person.id) : this.api.unfollow(person.id)).subscribe({
      next: () => {
        this.updateFollowed(person.id, followed);
        this.follows.reload();
        this.done(person.id);
      },
      error: (e: unknown) => {
        this.error.set(this.message(e));
        this.done(person.id);
      },
    });
  }

  private load(source: 'popular' | 'search', page: number): void {
    const query = this.query().trim();
    this.loading.set(true);
    (source === 'popular' ? this.api.popular(page) : this.api.search(query, page)).subscribe({
      next: (result) => {
        if (source === 'search' && query !== this.query().trim()) return; // réponse d'une recherche précédente
        const target = source === 'popular' ? this.popular : this.results;
        const known = new Set(page === 1 ? [] : target().items.map((p) => p.id));
        target.set({
          items: [...(page === 1 ? [] : target().items), ...result.results.filter((p) => !known.has(p.id))],
          page: result.page,
          totalPages: result.totalPages,
        });
        this.loading.set(false);
      },
      error: (e: unknown) => {
        this.error.set(this.message(e));
        this.loading.set(false);
      },
    });
  }

  private updateFollowed(id: number, followed: boolean): void {
    const patch = (l: Listing): Listing => ({ ...l, items: l.items.map((p) => (p.id === id ? { ...p, followed } : p)) });
    this.popular.update(patch);
    this.results.update(patch);
  }

  private done(id: number): void {
    this.pending.update((s) => {
      const next = new Set(s);
      next.delete(id);
      return next;
    });
  }

  private message(error: unknown): string {
    const body: unknown = error instanceof HttpErrorResponse ? error.error : null;
    return typeof body === 'object' && body !== null && typeof (body as { error?: unknown }).error === 'string'
      ? (body as { error: string }).error
      : this.t('Le service des célébrités est indisponible pour le moment.');
  }
}
