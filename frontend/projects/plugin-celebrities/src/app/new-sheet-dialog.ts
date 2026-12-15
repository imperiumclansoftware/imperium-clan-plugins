import { ChangeDetectionStrategy, Component, DestroyRef, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { UiAlert, UiButton, UiDialog, UiLoader, UiTab, UiTabs, UiTextField } from 'ic-angular-uikit';
import { I18n, TmdbClient, TmdbResult, TranslatePipe } from 'icc-sdk';
import { Observable, Subject, debounceTime, distinctUntilChanged } from 'rxjs';
import { DOMAIN, ImportedSheet, SheetInput, SheetsApi, WikiSearchResult, apiError } from './api';

/** Création d'une fiche : depuis TMDB, depuis Wikidata (plugin Wikipédia) ou saisie d'un simple nom. */
@Component({
  selector: 'celeb-new-sheet-dialog',
  imports: [FormsModule, TranslatePipe, UiAlert, UiButton, UiDialog, UiLoader, UiTab, UiTabs, UiTextField],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ui-dialog [title]="'Nouvelle fiche' | t" size="lg" [open]="open()" (closed)="closed.emit()">
      @if (open()) {
        <ui-text-field name="query" type="search" [label]="'Nom de la personnalité' | t" prefixIcon="fa:magnifying-glass" clearable
                       [ngModel]="query()" (ngModelChange)="search($event)" />
        <ui-tabs [ariaLabel]="'Source' | t" [(selectedIndex)]="tab">
          <ui-tab label="TMDB">
            @if (searching()) {
              <ui-loader [label]="'Recherche…' | t" />
            }
            <ul class="results">
              @for (p of tmdbResults(); track p.id) {
                <li>
                  @if (tmdb.imageUrl(p.profile_path ?? null, 'w92'); as src) {
                    <img [src]="src" alt="" loading="lazy" width="46" height="69" />
                  } @else {
                    <span class="nophoto" aria-hidden="true">👤</span>
                  }
                  <span class="who"><strong>{{ p.name }}</strong><span class="meta">{{ knownFor(p) }}</span></span>
                  <button uiButton size="sm" icon="fa:plus" [loading]="busy() === 'tmdb:' + p.id" [disabled]="busy() !== null" (click)="fromTmdb(p.id)">{{ 'Créer la fiche' | t }}</button>
                </li>
              }
            </ul>
          </ui-tab>
          @if (wikipedia()) {
            <ui-tab label="Wikidata">
              <ul class="results">
                @for (r of wikiResults(); track r.title) {
                  <li>
                    @if (r.image) {
                      <img [src]="api.commonsThumb(r.image, 120)" alt="" loading="lazy" width="46" height="69" />
                    } @else {
                      <span class="nophoto" aria-hidden="true">👤</span>
                    }
                    <span class="who"><strong>{{ r.title }}</strong><span class="meta">{{ r.description }}</span></span>
                    @if (r.wikidataId; as qid) {
                      <button uiButton size="sm" icon="fa:plus" [loading]="busy() === qid" [disabled]="busy() !== null" (click)="fromWikidata(qid)">{{ 'Créer la fiche' | t }}</button>
                    }
                  </li>
                }
              </ul>
            </ui-tab>
          }
          <ui-tab [label]="'Saisie manuelle' | t">
            <p class="muted">{{ 'Pour une personnalité absente des sources : la fiche est créée avec ce nom, vous la complétez ensuite.' | t }}</p>
            <button uiButton icon="fa:plus" [disabled]="!query().trim() || busy() !== null" [loading]="busy() === 'manual'" (click)="manual()">
              {{ 'Créer « {name} »' | t: { name: query().trim() } }}
            </button>
          </ui-tab>
        </ui-tabs>
        @if (error(); as e) {
          <ui-alert tone="danger">{{ e }}</ui-alert>
        }
      }
    </ui-dialog>
  `,
  styles: `
    .results { list-style: none; margin: .75rem 0 0; padding: 0; display: grid; gap: .5rem; max-block-size: 55vh; overflow: auto; }
    .results li { display: grid; grid-template-columns: 46px 1fr auto; gap: .75rem; align-items: center; }
    img, .nophoto { inline-size: 46px; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .25rem; background: var(--ui-color-surface-muted, #222); }
    .nophoto { display: grid; place-items: center; }
    .who { display: grid; min-inline-size: 0; }
    .meta, .muted { font-size: .85rem; color: var(--ui-color-text-muted); }
  `,
})
export class NewSheetDialog {
  protected readonly api = inject(SheetsApi);
  protected readonly tmdb = inject(TmdbClient);
  private readonly router = inject(Router);
  private readonly t = inject(I18n).scope(DOMAIN);
  private readonly queries = new Subject<string>();

  readonly open = input(false);
  readonly wikipedia = input(false);
  readonly closed = output();

  protected readonly tab = signal(0);
  protected readonly query = signal('');
  protected readonly tmdbResults = signal<readonly TmdbResult[]>([]);
  protected readonly wikiResults = signal<readonly WikiSearchResult[]>([]);
  protected readonly searching = signal(false);
  protected readonly busy = signal<string | null>(null);
  protected readonly error = signal<string | null>(null);

  constructor() {
    this.queries.pipe(debounceTime(400), distinctUntilChanged(), takeUntilDestroyed(inject(DestroyRef))).subscribe((q) => this.run(q));
  }

  protected search(value: string | null): void {
    this.query.set(value ?? '');
    this.queries.next((value ?? '').trim());
  }

  protected knownFor(p: TmdbResult): string {
    const works = Array.isArray(p['known_for']) ? (p['known_for'] as { title?: string; name?: string }[]) : [];
    return works.map((w) => w.title ?? w.name ?? '').filter((w) => w !== '').slice(0, 3).join(' · ');
  }

  protected fromTmdb(id: number): void {
    this.create(`tmdb:${id}`, this.api.import({ tmdbId: id }));
  }

  protected fromWikidata(qid: string): void {
    this.create(qid, this.api.import({ wikidataId: qid }));
  }

  protected manual(): void {
    const input: SheetInput = {
      name: this.query().trim(), birthName: null, alsoKnownAs: [], biography: null, birthDate: null, deathDate: null, birthPlace: null,
      gender: null, nationalities: [], occupations: [], heightCm: null, netWorthUsd: null, website: null, socials: [], tmdbId: null,
      wikidataId: null, imdbId: null,
    };
    this.create('manual', this.api.create(input));
  }

  private create(key: string, call: Observable<ImportedSheet>): void {
    this.busy.set(key);
    this.error.set(null);
    call.subscribe({
      next: (sheet: ImportedSheet) => {
        this.busy.set(null);
        this.closed.emit();
        void this.router.navigateByUrl(sheet.url, { state: { mediaQueued: sheet.mediaQueued === true } });
      },
      error: (e: unknown) => {
        this.busy.set(null);
        this.error.set(apiError(e, this.t('Création impossible pour le moment.')));
      },
    });
  }

  private run(query: string): void {
    this.error.set(null);
    if (query.length < 2) {
      this.tmdbResults.set([]);
      this.wikiResults.set([]);
      return;
    }
    this.searching.set(true);
    this.tmdb.search('person', query).subscribe({
      next: (page) => {
        if (query === this.query().trim()) this.tmdbResults.set(page.results.slice(0, 20));
        this.searching.set(false);
      },
      error: (e: unknown) => {
        this.searching.set(false);
        this.error.set(apiError(e, this.t('La recherche TMDB a échoué.')));
      },
    });
    if (this.wikipedia()) {
      this.api.wikiSearch(query).subscribe({
        next: (results) => {
          if (query === this.query().trim()) this.wikiResults.set(results);
        },
        error: () => this.wikiResults.set([]),
      });
    }
  }
}
