import { ChangeDetectionStrategy, Component, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { UiAlert, UiButton, UiDialog, UiDialogFooter, UiLoader, UiSelect, UiTextField } from 'ic-angular-uikit';
import { I18n, TmdbClient, TranslatePipe, i18nKey } from 'icc-sdk';
import { Observable, concat, toArray } from 'rxjs';
import { Candidate, DOMAIN, IMAGE_SOURCES, ImageSource, ImmichAlbum, ImmichPerson, PLATFORMS, Sheet, SheetsApi, apiError } from './api';
import { AssetPipe } from './asset';

type RemoteSource = Exclude<ImageSource, 'upload'>;
type Next = string | number | null;
const CHUNK = 50;

/**
 * Choix d'images dans une source puis copie dans la galerie (tâche de fond). Les vignettes sont servies par
 * l'instance (proxys TMDB, Wikipédia, Openverse, Immich, fichiers du téléchargeur) : aucune image externe dans la page.
 */
@Component({
  selector: 'celeb-gallery-import',
  imports: [AssetPipe, FormsModule, TranslatePipe, UiAlert, UiButton, UiDialog, UiDialogFooter, UiLoader, UiSelect, UiTextField],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ui-dialog [title]="'Ajouter des images : {source}' | t: { source: (labels[source()] | t) }" size="lg" [open]="true" (closed)="closed.emit()">
      <div class="filters">
        @switch (source()) {
          @case ('wikimedia') {
            <ui-select name="mode" [label]="'Recherche' | t" [options]="commonsModes" [(ngModel)]="commonsMode" (ngModelChange)="reload()" />
            <ui-text-field class="grow" name="value" type="search" [label]="(commonsMode === 'category' ? 'Catégorie Commons' : 'Mots-clés') | t"
                           [(ngModel)]="commonsValue" (keydown.enter)="reload()" />
            <button uiButton variant="outline" icon="fa:magnifying-glass" (click)="reload()">{{ 'Chercher' | t }}</button>
          }
          @case ('openverse') {
            <ui-text-field class="grow" name="query" type="search" [label]="'Mots-clés' | t" [(ngModel)]="openverseQuery" (keydown.enter)="reload()" />
            <button uiButton variant="outline" icon="fa:magnifying-glass" (click)="reload()">{{ 'Chercher' | t }}</button>
          }
          @case ('immich') {
            <ui-select name="kind" [label]="'Parcourir' | t" [options]="immichKinds" [(ngModel)]="immichKind" (ngModelChange)="immichTarget = ''; candidates.set([])" />
            @if (immichKind === 'album') {
              <ui-select class="grow" name="album" [label]="'Album' | t" [options]="albumOptions()" [(ngModel)]="immichTarget" (ngModelChange)="reload()" />
            } @else {
              <ui-select class="grow" name="person" [label]="'Personne' | t" [options]="peopleOptions()" [(ngModel)]="immichTarget" (ngModelChange)="reload()" />
            }
          }
          @case ('downloader') {
            <ui-select name="platform" [label]="'Réseau' | t" [options]="platformOptions()" [(ngModel)]="platform" (ngModelChange)="reload()" />
            <ui-text-field class="grow" name="author" type="search" [label]="'Compte' | t" [hint]="'Vide : tous les comptes.' | t"
                           [(ngModel)]="author" (keydown.enter)="reload()" />
            <button uiButton variant="outline" icon="fa:magnifying-glass" (click)="reload()">{{ 'Filtrer' | t }}</button>
          }
        }
      </div>

      @if (error(); as e) {
        <ui-alert tone="danger">{{ e }}</ui-alert>
      }
      <ul class="grid" role="listbox" [attr.aria-label]="'Images proposées' | t" aria-multiselectable="true">
        @for (c of candidates(); track c.ref) {
          @let done = already().has(c.ref);
          <li role="option" [attr.aria-selected]="selection().has(c.ref)">
            <button type="button" class="tile" [class.on]="selection().has(c.ref)" [class.done]="done" [disabled]="done" (click)="toggle(c.ref)"
                    [attr.aria-label]="c.label ?? c.ref" [attr.aria-pressed]="selection().has(c.ref)">
              <img [src]="c.thumbUrl | asset" alt="" loading="lazy" />
              @if (done) { <span class="mark">{{ 'Déjà ajoutée' | t }}</span> }
              @else if (selection().has(c.ref)) { <span class="mark check" aria-hidden="true">✓</span> }
            </button>
            @if (c.detail) { <small class="detail">{{ c.detail }}</small> }
          </li>
        }
      </ul>
      @if (loading()) {
        <ui-loader [label]="'Chargement…' | t" />
      } @else if (candidates().length === 0) {
        <p class="muted">{{ emptyText() | t }}</p>
      } @else if (next() !== null) {
        <button uiButton variant="outline" (click)="more()">{{ 'Charger plus' | t }}</button>
      }

      @if (source() === 'openverse') {
        <p class="note">
          {{ 'Photos sous licence libre trouvées avec Openverse, qui ne les cautionne ni ne vérifie leurs licences : vérifiez la licence de chaque image (certaines interdisent l’utilisation commerciale ou la modification).' | t }}
          @if (openverseTotal() > 0) { {{ '{count} résultat(s), 240 consultables au plus.' | t: { count: openverseTotal() } }} }
        </p>
      }
      @if (source() === 'wikimedia' || source() === 'openverse') {
        <p class="note">{{ 'Auteur et licence de chaque image sont conservés avec la copie : respectez-les en cas de réutilisation.' | t }}</p>
      }

      <footer uiDialogFooter>
        <span class="selected">{{ '{count} sélectionnée(s)' | t: { count: selection().size } }}</span>
        <button uiButton variant="ghost" (click)="closed.emit()">{{ 'Annuler' | t }}</button>
        <button uiButton icon="fa:download" [disabled]="selection().size === 0 || saving()" [loading]="saving()" (click)="submit()">
          {{ 'Ajouter à la galerie' | t }}
        </button>
      </footer>
    </ui-dialog>
  `,
  styles: `
    .filters { display: flex; flex-wrap: wrap; gap: .75rem; align-items: end; margin-block-end: 1rem; }
    .grow { flex: 1 1 14rem; }
    .grid { list-style: none; margin: 0; padding: 0; display: grid; gap: .5rem; grid-template-columns: repeat(auto-fill, minmax(7.5rem, 1fr)); max-block-size: 55vh; overflow: auto; }
    .grid li { display: grid; gap: .2rem; min-inline-size: 0; }
    .tile { position: relative; display: block; inline-size: 100%; aspect-ratio: 1; padding: 0; border: 2px solid transparent; border-radius: .5rem; overflow: hidden;
      cursor: pointer; background: var(--ui-color-surface-muted, #222); }
    .tile img { inline-size: 100%; block-size: 100%; object-fit: cover; }
    .tile.on { border-color: var(--ui-color-primary, #c9a227); }
    .tile.done { opacity: .5; cursor: default; }
    .mark { position: absolute; inset-block-end: .25rem; inset-inline-start: .25rem; padding: .05rem .4rem; border-radius: 1rem; font-size: .7rem;
      background: rgb(0 0 0 / .7); color: #fff; }
    .mark.check { inset-block-start: .25rem; inset-block-end: auto; inset-inline-start: auto; inset-inline-end: .25rem; font-size: .9rem; }
    .detail { font-size: .7rem; color: var(--ui-color-text-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .muted, .note, .selected { color: var(--ui-color-text-muted); font-size: .85rem; }
    .selected { margin-inline-end: auto; }
  `,
})
export class GalleryImport implements OnInit {
  private readonly api = inject(SheetsApi);
  private readonly tmdb = inject(TmdbClient);
  private readonly t = inject(I18n).scope(DOMAIN);

  readonly source = input.required<RemoteSource>();
  readonly sheet = input.required<Sheet>();
  /** Album Immich rattaché à la fiche ('' : aucun) : présélectionné. */
  readonly album = input('');
  readonly closed = output();
  /** Nombre d'images mises en file. */
  readonly queued = output<number>();

  protected readonly labels = IMAGE_SOURCES;
  protected readonly candidates = signal<readonly Candidate[]>([]);
  protected readonly selection = signal<ReadonlySet<string>>(new Set());
  /** Références déjà présentes dans la galerie (signalées et non sélectionnables). */
  protected readonly already = signal<ReadonlySet<string>>(new Set());
  protected readonly next = signal<Next>(null);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly error = signal<string | null>(null);

  protected readonly albums = signal<readonly ImmichAlbum[]>([]);
  protected readonly people = signal<readonly ImmichPerson[]>([]);
  protected readonly accounts = signal<readonly { platform: string; handle: string }[]>([]);

  protected openverseQuery = '';
  protected readonly openverseTotal = signal(0);
  protected commonsMode: 'category' | 'search' = 'search';
  protected commonsValue = '';
  protected immichKind: 'album' | 'person' = 'album';
  protected immichTarget = '';
  protected platform = '';
  protected author = '';

  protected readonly commonsModes = [
    { value: 'category' as const, label: this.t('Catégorie') },
    { value: 'search' as const, label: this.t('Mots-clés') },
  ];
  protected readonly immichKinds = [
    { value: 'album' as const, label: this.t('Albums') },
    { value: 'person' as const, label: this.t('Personnes reconnues') },
  ];
  protected readonly albumOptions = computed(() => this.albums().map((a) => ({ value: a.id, label: `${a.name} (${a.assetCount})` })));
  protected readonly peopleOptions = computed(() => this.people().map((p) => ({ value: p.id, label: p.name ?? this.t('Sans nom') })));
  protected readonly platformOptions = computed(() => [
    { value: '', label: this.t('Tous les réseaux') },
    ...['instagram', 'facebook', 'tiktok', 'youtube'].map((p) => ({ value: p, label: PLATFORMS[p] ?? p })),
  ]);
  protected readonly emptyText = computed(() =>
    this.source() === 'immich' && !this.immichTarget ? i18nKey('Choisissez un album ou une personne.') : i18nKey('Aucune image à proposer.'),
  );

  ngOnInit(): void {
    const sheet = this.sheet();
    switch (this.source()) {
      case 'wikimedia':
        this.commonsMode = sheet.commonsCategory ? 'category' : 'search';
        this.commonsValue = sheet.commonsCategory ?? sheet.name;
        this.reload();
        break;
      case 'openverse':
        this.openverseQuery = sheet.name;
        this.reload();
        break;
      case 'immich':
        if (this.album()) {
          this.immichKind = 'album';
          this.immichTarget = this.album();
          this.reload();
        }
        this.api.immichAlbums().subscribe({ next: (a) => this.albums.set(a), error: (e: unknown) => this.fail(e) });
        this.api.immichPeople().subscribe({ next: (p) => this.people.set(p.items.filter((x) => x.name)), error: () => this.people.set([]) });
        break;
      case 'downloader': {
        const account = sheet.socials.find((s) => ['instagram', 'facebook', 'tiktok', 'youtube'].includes(s.platform));
        if (account) {
          this.platform = account.platform;
          this.author = account.handle;
        }
        this.reload();
        break;
      }
      default:
        this.reload();
    }
  }

  protected toggle(ref: string): void {
    this.selection.update((set) => {
      const next = new Set(set);
      if (next.has(ref)) next.delete(ref);
      else if (next.size < 200) next.add(ref);
      return next;
    });
  }

  protected reload(): void {
    this.candidates.set([]);
    this.next.set(null);
    this.load(null);
  }

  protected more(): void {
    this.load(this.next());
  }

  protected submit(): void {
    const refs = [...this.selection()];
    const source = this.source();
    const chunks: Observable<{ items: unknown[]; skipped: number }>[] = [];
    for (let i = 0; i < refs.length; i += CHUNK) chunks.push(this.api.importImages(this.sheet().id, source, refs.slice(i, i + CHUNK)));
    this.saving.set(true);
    concat(...chunks).pipe(toArray()).subscribe({
      next: (results) => {
        this.saving.set(false);
        this.queued.emit(results.reduce((n, r) => n + r.items.length, 0));
      },
      error: (e: unknown) => {
        this.saving.set(false);
        this.fail(e);
      },
    });
  }

  private load(cursor: Next): void {
    this.error.set(null);
    const id = this.sheet().id;
    const append = (items: Candidate[], next: Next, imported?: readonly string[]): void => {
      const known = new Set(this.candidates().map((c) => c.ref));
      this.candidates.update((list) => [...list, ...items.filter((c) => !known.has(c.ref))]);
      this.next.set(next);
      if (imported) this.already.update((set) => new Set([...set, ...imported]));
      this.loading.set(false);
    };
    const error = (e: unknown): void => {
      this.loading.set(false);
      this.fail(e);
    };
    this.loading.set(true);
    switch (this.source()) {
      case 'tmdb':
        this.api.tmdbImages(id).subscribe({
          next: (r) =>
            append(
              r.items.map((i) => ({ ref: i.ref, thumbUrl: this.tmdb.imageUrl(i.ref, 'w185') ?? '', detail: i.width && i.height ? `${i.width} × ${i.height}` : null })),
              null,
              r.imported,
            ),
          error,
        });
        break;
      case 'wikimedia': {
        const value = this.commonsValue.trim();
        if (!value) {
          this.loading.set(false);
          return;
        }
        this.api.commons(this.commonsMode === 'category' ? { category: value } : { q: value }, typeof cursor === 'string' ? cursor : null).subscribe({
          next: (r) =>
            append(
              r.items.map((f) => ({ ref: f.file, thumbUrl: this.api.commonsThumb(f.file, 330), label: f.description ?? f.file, detail: [f.author, f.license].filter(Boolean).join(' · ') })),
              r.next,
            ),
          error,
        });
        break;
      }
      case 'openverse': {
        const q = this.openverseQuery.trim();
        if (!q) {
          this.loading.set(false);
          return;
        }
        const page = typeof cursor === 'number' ? cursor : 1;
        this.api.openverse(q, page).subscribe({
          next: (r) => {
            this.openverseTotal.set(r.total);
            append(
              r.items.map((i) => ({
                ref: i.id,
                thumbUrl: this.api.openverseThumb(i.id),
                label: i.title ?? i.id,
                detail: [i.creator, i.license].filter(Boolean).join(' · '),
              })),
              r.page < r.pageCount ? r.page + 1 : null,
            );
          },
          error,
        });
        break;
      }
      case 'immich': {
        if (!this.immichTarget) {
          this.loading.set(false);
          return;
        }
        const filter = this.immichKind === 'album' ? { album: this.immichTarget } : { person: this.immichTarget };
        this.api.immichAssets(filter, typeof cursor === 'string' ? cursor : null).subscribe({
          next: (r) => append(r.items.map((a) => ({ ref: a.id, thumbUrl: this.api.immichThumb(a.id), label: a.fileName, detail: a.takenAt?.slice(0, 10) ?? null })), r.next),
          error,
        });
        break;
      }
      case 'downloader':
        this.api.downloads(id, this.platform, this.author.trim(), typeof cursor === 'number' ? cursor : 0).subscribe({
          next: (r) =>
            append(
              r.items.map((i) => ({ ref: i.ref, thumbUrl: i.url, label: i.title ?? i.name, detail: i.author ? `@${i.author}` : (PLATFORMS[i.platform] ?? i.platform) })),
              r.nextOffset,
              r.imported,
            ),
          error,
        });
        break;
    }
  }

  private fail(error: unknown): void {
    this.error.set(apiError(error, this.t('Cette source est indisponible pour le moment.')));
  }
}
