import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { UiAlert, UiBadge, UiButton, UiCheckbox, UiDialog, UiDialogFooter, UiLoader, UiProgress, UiSelect, UiSelectOption } from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { EMPTY, catchError, concatMap, from, map, of, reduce, retry, throwError, timer } from 'rxjs';
import { AlbumCandidate, AlbumEntry, AlbumTarget, DEPARTMENTS, DOMAIN, SheetsApi, apiError } from './api';

/** Albums envoyés par appel d'import (limite du serveur). */
const CHUNK = 100;

type RowState = 'pending' | 'done' | 'none' | 'error';

interface Row {
  readonly album: AlbumEntry;
  readonly state: RowState;
  readonly candidates: readonly AlbumCandidate[];
  /** `tmdb:<id>`, `sheet:<uuid>` ou '' (ne pas importer). */
  readonly choice: string;
  readonly selected: boolean;
  readonly ambiguous: boolean;
}

/**
 * Création de fiches depuis les noms des albums Immich : chaque album dont le nom ressemble à celui d'une personne
 * est rapproché d'une fiche existante du même nom, sinon de la personne TMDB la plus populaire portant exactement
 * ce nom. Le membre vérifie les propositions (homonymes décochés), puis le serveur crée les fiches, rattache les
 * albums et importe leurs photos en tâche de fond.
 */
@Component({
  selector: 'celeb-immich-albums-dialog',
  imports: [FormsModule, RouterLink, TranslatePipe, UiAlert, UiBadge, UiButton, UiCheckbox, UiDialog, UiDialogFooter, UiLoader, UiProgress, UiSelect],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ui-dialog [title]="'Importer depuis les albums Immich' | t" size="lg" [open]="true" (closed)="closed.emit()">
      @if (error(); as e) {
        <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">{{ e }}</ui-alert>
      }
      @if (result(); as r) {
        <ui-alert tone="success">
          {{ '{count} album(s) en cours d’import : les fiches, puis leurs photos, apparaissent au fil des minutes.' | t: { count: r.queued } }}
          @if (r.skipped > 0) {
            {{ '{count} album(s) ignoré(s) (déjà rattachés entre-temps).' | t: { count: r.skipped } }}
          }
        </ui-alert>
      } @else if (rows(); as list) {
        <p class="muted">
          {{ 'Chaque album dont le nom est celui d’une personne est associé à la fiche existante du même nom, sinon à la personne TMDB la plus connue portant exactement ce nom. La fiche est créée, l’album lui est rattaché et ses photos sont copiées dans la galerie.' | t }}
        </p>
        <p class="summary">
          <ui-badge tone="primary" pill>{{ '{count} album(s) à examiner' | t: { count: list.length } }}</ui-badge>
          @if (linked() > 0) {
            <ui-badge pill>{{ '{count} déjà rattaché(s)' | t: { count: linked() } }}</ui-badge>
          }
          @if (unnamed().length > 0) {
            <ui-badge pill>{{ '{count} sans nom de personne' | t: { count: unnamed().length } }}</ui-badge>
          }
        </p>
        @if (!tmdb()) {
          <ui-alert tone="warning">{{ 'TMDB n’est pas configuré : seuls les albums portant le nom d’une fiche existante peuvent être rattachés.' | t }}</ui-alert>
        }
        @if (searchLeft() > 0) {
          <ui-progress [value]="list.length - searchLeft()" [max]="list.length"
                       [label]="'Recherche sur TMDB : {count} album(s) restant(s)…' | t: { count: searchLeft() }" />
        }
        @if (list.length > 0) {
          <div class="tools">
            <button uiButton variant="ghost" size="sm" (click)="selectAll(true)">{{ 'Tout cocher' | t }}</button>
            <button uiButton variant="ghost" size="sm" (click)="selectAll(false)">{{ 'Tout décocher' | t }}</button>
          </div>
          <ul class="rows">
            @for (row of list; track row.album.id) {
              <li class="row">
                <ui-checkbox [checked]="row.selected" [disabled]="!row.choice" (checkedChange)="patch(row.album.id, { selected: $event })">
                  <span class="visually-hidden">{{ row.album.name }}</span>
                </ui-checkbox>
                @if (row.album.thumbnailAssetId) {
                  <img [src]="thumb(row.album.thumbnailAssetId)" alt="" loading="lazy" width="56" height="56" />
                } @else {
                  <span class="noimg" aria-hidden="true"></span>
                }
                <div class="album">
                  <strong>{{ row.album.name }}</strong>
                  <span class="muted">{{ '{count} photo(s)' | t: { count: row.album.assetCount } }}</span>
                </div>
                <div class="target">
                  @switch (row.state) {
                    @case ('pending') {
                      <ui-loader size="sm" [label]="'Recherche…' | t" />
                    }
                    @case ('error') {
                      <span class="muted">{{ 'Recherche TMDB impossible pour cet album.' | t }}</span>
                    }
                    @default {
                      @if (row.album.existing; as sheet) {
                        <span>{{ 'Fiche existante :' | t }} <a [routerLink]="sheet.url">{{ sheet.name }}</a></span>
                      } @else {
                        <ui-select [name]="'target-' + row.album.id" [label]="'Personne' | t" [options]="options(row)"
                                   [ngModel]="row.choice" (ngModelChange)="choose(row.album.id, $event)" />
                        @if (row.ambiguous && row.choice) {
                          <ui-badge tone="warning" pill>{{ 'Homonymes : vérifiez' | t }}</ui-badge>
                        } @else if (row.state === 'none') {
                          <span class="muted">{{ 'Aucune personne de ce nom sur TMDB : choisissez parmi les résultats.' | t }}</span>
                        }
                      }
                    }
                  }
                </div>
              </li>
            }
          </ul>
        } @else {
          <p>{{ 'Aucun album à importer : ils sont déjà rattachés à des fiches ou ne portent pas un nom de personne.' | t }}</p>
        }
        @if (unnamed().length > 0) {
          <details class="unnamed">
            <summary>{{ 'Albums ignorés (le nom ne ressemble pas à celui d’une personne)' | t }}</summary>
            <p class="muted">{{ names(unnamed()) }}</p>
          </details>
        }
      } @else if (!error()) {
        <ui-loader [label]="'Lecture des albums Immich…' | t" />
      }
      <footer uiDialogFooter>
        <button uiButton variant="ghost" (click)="closed.emit()">{{ (result() ? 'Fermer' : 'Annuler') | t }}</button>
        @if (!result()) {
          <button uiButton icon="celeb:images" [loading]="importing()" [disabled]="count() === 0 || importing()" (click)="start()">
            {{ 'Importer {count} album(s)' | t: { count: count() } }}
          </button>
        }
      </footer>
    </ui-dialog>
  `,
  styles: `
    .summary { display: flex; flex-wrap: wrap; gap: .5rem; }
    .tools { display: flex; gap: .5rem; justify-content: end; }
    .rows { list-style: none; margin: .5rem 0 1rem; padding: 0; display: grid; gap: .5rem; }
    .row { display: grid; grid-template-columns: auto 3.5rem minmax(10rem, 1fr) minmax(14rem, 1.6fr); gap: .75rem; align-items: center;
      padding-block: .5rem; border-block-end: 1px solid var(--ui-color-border, #444); }
    .row img, .noimg { inline-size: 3.5rem; block-size: 3.5rem; object-fit: cover; border-radius: .5rem; background: var(--ui-color-surface-muted, #222); }
    .album { display: grid; gap: .15rem; min-inline-size: 0; overflow-wrap: anywhere; }
    .target { display: grid; gap: .35rem; justify-items: start; min-inline-size: 0; }
    .target ui-select { inline-size: 100%; }
    .muted { color: var(--ui-color-text-muted); }
    .visually-hidden { position: absolute; inline-size: 1px; block-size: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
    .unnamed summary { cursor: pointer; }
    @media (max-width: 40rem) { .row { grid-template-columns: auto 3.5rem 1fr; } .target { grid-column: 1 / -1; } }
  `,
})
export class ImmichAlbumsDialog implements OnInit {
  private readonly api = inject(SheetsApi);
  private readonly t = inject(I18n).scope(DOMAIN);
  private readonly destroyRef = inject(DestroyRef);

  readonly closed = output();
  /** Import lancé (nombre d'albums mis en file). */
  readonly imported = output<number>();

  protected readonly rows = signal<readonly Row[] | null>(null);
  protected readonly linked = signal(0);
  protected readonly unnamed = signal<readonly AlbumEntry[]>([]);
  protected readonly tmdb = signal(true);
  protected readonly error = signal<string | null>(null);
  protected readonly importing = signal(false);
  protected readonly result = signal<{ queued: number; skipped: number } | null>(null);
  protected readonly searchLeft = computed(() => (this.rows() ?? []).filter((r) => r.state === 'pending').length);
  protected readonly count = computed(() => (this.rows() ?? []).filter((r) => r.selected && r.choice).length);

  ngOnInit(): void {
    this.api.albums().pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (list) => {
        this.tmdb.set(list.tmdb);
        this.linked.set(list.items.filter((a) => a.celebrity).length);
        const free = list.items.filter((a) => !a.celebrity);
        this.unnamed.set(free.filter((a) => !a.personName));
        const rows: Row[] = free.filter((a) => a.personName && (a.existing || list.tmdb)).map((album) => album.existing
          ? { album, state: 'done', candidates: [], choice: `sheet:${album.existing.id}`, selected: true, ambiguous: false }
          : { album, state: 'pending', candidates: [], choice: '', selected: false, ambiguous: false });
        this.rows.set(rows);
        this.search(rows.filter((r) => r.state === 'pending').map((r) => r.album));
      },
      error: (e: unknown) => this.error.set(apiError(e, this.t('Lecture des albums Immich impossible pour le moment.'))),
    });
  }

  /** Une recherche TMDB par album, l'une après l'autre ; quota du plugin atteint (429) : nouvel essai 10 s plus tard. */
  private search(albums: readonly AlbumEntry[]): void {
    from(albums).pipe(
      concatMap((album) => this.api.albumMatch(album.personName ?? album.name).pipe(
        retry({ count: 6, delay: (e: unknown) => e instanceof HttpErrorResponse && e.status === 429 ? timer(10_000) : throwError(() => e) }),
        map((match) => ({ album, match })),
        catchError(() => {
          this.patch(album.id, { state: 'error' });
          return EMPTY;
        }),
      )),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe(({ album, match }) => {
      const pick = match.candidates.find((c) => c.id === match.match);
      const usable = pick !== undefined && !pick.sheet?.hasAlbum;
      this.patch(album.id, {
        state: pick ? 'done' : 'none',
        candidates: match.candidates,
        choice: usable ? `tmdb:${pick.id}` : '',
        // Un homonyme exact rend le choix incertain : proposé mais à cocher par le membre.
        selected: usable && !match.ambiguous,
        ambiguous: match.ambiguous,
      });
    });
  }

  protected patch(albumId: string, changes: Partial<Row>): void {
    this.rows.update((rows) => rows?.map((r) => (r.album.id === albumId ? { ...r, ...changes } : r)) ?? null);
  }

  protected choose(albumId: string, choice: string | null): void {
    this.patch(albumId, { choice: choice ?? '', selected: !!choice });
  }

  protected selectAll(selected: boolean): void {
    this.rows.update((rows) => rows?.map((r) => ({ ...r, selected: selected && !!r.choice })) ?? null);
  }

  protected options(row: Row): UiSelectOption<string>[] {
    return [
      { value: '', label: this.t('Ne pas importer') },
      ...row.candidates.map((c) => {
        const department = DEPARTMENTS[c.department] ? this.t(DEPARTMENTS[c.department]) : c.department;
        const details = [department, c.knownFor.slice(0, 2).join(', ')].filter(Boolean).join(' · ');
        const sheet = c.sheet ? (c.sheet.hasAlbum ? this.t(' (fiche avec un autre album)') : this.t(' (fiche existante)')) : '';
        return { value: `tmdb:${c.id}`, label: `${c.name}${details ? ` — ${details}` : ''}${sheet}`, disabled: c.sheet?.hasAlbum ?? false };
      }),
    ];
  }

  protected thumb(assetId: string): string {
    return this.api.immichThumb(assetId);
  }

  protected names(albums: readonly AlbumEntry[]): string {
    return albums.map((a) => a.name).join(' · ');
  }

  protected start(): void {
    const targets: AlbumTarget[] = [];
    for (const row of this.rows() ?? []) {
      if (!row.selected) continue;
      const [kind, id] = row.choice.split(':');
      if (kind === 'tmdb' && Number(id) > 0) targets.push({ albumId: row.album.id, tmdbId: Number(id) });
      else if (kind === 'sheet' && id) targets.push({ albumId: row.album.id, celebrityId: id });
    }
    if (targets.length === 0) return;
    const chunks: AlbumTarget[][] = [];
    for (let i = 0; i < targets.length; i += CHUNK) chunks.push(targets.slice(i, i + CHUNK));
    this.importing.set(true);
    from(chunks).pipe(
      concatMap((chunk) => this.api.importAlbums(chunk).pipe(
        retry({ count: 3, delay: (e: unknown) => e instanceof HttpErrorResponse && e.status === 429 ? timer(15_000) : throwError(() => e) }),
      )),
      reduce((sum, r) => ({ queued: sum.queued + r.queued, skipped: sum.skipped + r.skipped }), { queued: 0, skipped: 0 }),
      catchError((e: unknown) => {
        this.error.set(apiError(e, this.t('Import impossible pour le moment.')));
        return of(null);
      }),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe((total) => {
      this.importing.set(false);
      if (total) {
        this.result.set(total);
        this.imported.emit(total.queued);
      }
    });
  }
}
