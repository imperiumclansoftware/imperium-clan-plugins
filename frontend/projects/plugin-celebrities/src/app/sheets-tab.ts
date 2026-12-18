import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { UiAlert, UiButton, UiLoader, UiTextField } from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { Subject, debounceTime, distinctUntilChanged } from 'rxjs';
import { DOMAIN, SheetList, SheetsApi, apiError } from './api';
import { SheetCard } from './sheet-card';

const EMPTY: SheetList = { items: [], total: 0, page: 0, pages: 1 };

/** Onglet « Fiches » : fiches locales, recherche par nom, chargement par pages. */
@Component({
  selector: 'celeb-sheets-tab',
  imports: [FormsModule, TranslatePipe, UiAlert, UiButton, UiLoader, UiTextField, SheetCard],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="bar">
      <ui-text-field class="search" [label]="'Rechercher une fiche' | t" type="search" prefixIcon="fa:magnifying-glass" clearable
                     [ngModel]="query()" (ngModelChange)="search($event)" />
      @if (canEdit()) {
        <div class="actions">
          @if (immich()) {
            <button uiButton variant="outline" icon="celeb:images" (click)="importAlbums.emit()">{{ 'Importer depuis les albums Immich' | t }}</button>
          }
          <button uiButton icon="fa:plus" (click)="create.emit()">{{ 'Nouvelle fiche' | t }}</button>
        </div>
      }
    </div>
    @if (error(); as e) {
      <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">{{ e }}</ui-alert>
    }
    <ul class="grid">
      @for (sheet of listing().items; track sheet.id) {
        <li><celeb-sheet-card [sheet]="sheet" /></li>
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
          @if (canEdit()) { {{ 'Créez-en depuis l’onglet « Découvrir » ou avec « Nouvelle fiche ».' | t }} }
        }
      </p>
    } @else if (listing().page < listing().pages) {
      <button uiButton variant="outline" (click)="load(listing().page + 1)">{{ 'Charger plus' | t }}</button>
    }
  `,
  styles: `
    .bar { display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; justify-content: space-between; margin-block: 1rem; }
    .actions { display: flex; flex-wrap: wrap; gap: .5rem; }
    .search { flex: 1 1 18rem; max-inline-size: 26rem; }
    .grid { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: 1.25rem 1rem; grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr)); }
    .muted { color: var(--ui-color-text-muted); }
  `,
})
export class SheetsTab {
  private readonly api = inject(SheetsApi);
  private readonly t = inject(I18n).scope(DOMAIN);
  private readonly queries = new Subject<string>();

  readonly canEdit = input(false);
  /** Albums Immich consultables : bouton « Importer depuis les albums Immich ». */
  readonly immich = input(false);
  readonly create = output();
  readonly importAlbums = output();
  /** Nombre total de fiches (libellé de l'onglet). */
  readonly total = output<number>();

  protected readonly query = signal('');
  protected readonly listing = signal<SheetList>(EMPTY);
  protected readonly loading = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly empty = computed(() => this.listing().items.length === 0);

  /** Recharge la première page (après un import, par exemple). */
  reload(): void {
    this.load(1);
  }

  constructor() {
    this.queries.pipe(debounceTime(300), distinctUntilChanged(), takeUntilDestroyed(inject(DestroyRef))).subscribe(() => this.load(1));
    this.load(1);
  }

  protected search(value: string | null): void {
    this.query.set(value ?? '');
    this.queries.next((value ?? '').trim());
  }

  protected load(page: number): void {
    const query = this.query().trim();
    if (page === 1) this.listing.set(EMPTY);
    this.loading.set(true);
    this.api.list(query, page).subscribe({
      next: (result) => {
        if (query !== this.query().trim()) return;
        const known = new Set(page === 1 ? [] : this.listing().items.map((s) => s.id));
        this.listing.set({ ...result, items: [...(page === 1 ? [] : this.listing().items), ...result.items.filter((s) => !known.has(s.id))] });
        if (query === '') this.total.emit(result.total);
        this.loading.set(false);
      },
      error: (e: unknown) => {
        this.error.set(apiError(e, this.t('Le service des célébrités est indisponible pour le moment.')));
        this.loading.set(false);
      },
    });
  }
}
