import { ChangeDetectionStrategy, Component, DestroyRef, computed, effect, inject, input, linkedSignal, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { UiAlert, UiBadge, UiButton, UiDialog, UiDialogFooter, UiLoader, UiSelect, UiSelectOption, UiTextField } from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { DOMAIN, GalleryImage, IMAGE_SOURCES, ImageSource, ImmichAlbum, Sheet, SheetStatus, SheetsApi, apiError } from './api';
import { DuplicatesDialog } from './duplicates-dialog';
import { GalleryImport } from './gallery-import';
import { AssetPipe } from './asset';

type RemoteSource = Exclude<ImageSource, 'upload'>;
const MAX_UPLOAD = 25 * 1024 * 1024;

/** Galerie d'une fiche : images copiées localement, import depuis les sources, portrait, légendes. */
@Component({
  selector: 'celeb-gallery',
  imports: [AssetPipe, FormsModule, TranslatePipe, UiAlert, UiBadge, UiButton, UiDialog, UiDialogFooter, UiLoader, UiSelect, UiTextField, GalleryImport, DuplicatesDialog],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <header class="head">
      <h2>{{ 'Galerie' | t }} @if (total() > 0) { <span class="count">({{ total() }})</span> }</h2>
      @if (canEdit()) {
        <div class="actions" role="group" [attr.aria-label]="'Ajouter des images' | t">
          @for (source of sources(); track source) {
            <button uiButton variant="outline" size="sm" icon="fa:download" (click)="importing.set(source)">{{ labels[source] | t }}</button>
          }
          @if (status()?.gallery?.duplicates && total() > 1) {
            <button uiButton variant="outline" size="sm" icon="fa:copy" (click)="cleaning.set(true)">{{ 'Nettoyer les doublons' | t }}</button>
          }
          <input #picker class="picker" type="file" accept="image/jpeg,image/png,image/webp" multiple tabindex="-1" aria-hidden="true" (change)="upload($event)" />
          <button uiButton variant="outline" size="sm" icon="fa:upload" [loading]="uploading()" [disabled]="uploading()" (click)="picker.click()">
            {{ 'Envoyer des images' | t }}
          </button>
        </div>
      }
    </header>
    @if (canEdit() && status()?.gallery?.immich) {
      <div class="album">
        <ui-select class="album__select" name="immichAlbum" [label]="'Album Immich de la fiche' | t" [options]="albumOptions()"
                   [hint]="'Présélectionné à l’import depuis Immich.' | t"
                   [ngModel]="albumId()" (ngModelChange)="linkAlbum($event)" [disabled]="linking() || syncing()" />
        <button uiButton variant="outline" size="sm" icon="celeb:images" [loading]="syncing()" [disabled]="!albumId() || syncing() || linking()"
                (click)="importAlbum()">{{ 'Importer tout l’album' | t }}</button>
      </div>
    }
    @if (error(); as e) {
      <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">{{ e }}</ui-alert>
    }
    @if (notice(); as n) {
      <ui-alert tone="success" dismissible (dismissed)="notice.set(null)">{{ n }}</ui-alert>
    }

    @if (images().length > 0) {
      <ul class="grid">
        @for (image of images(); track image.id) {
          <li>
            <button type="button" class="tile" [class.failed]="image.status === 'failed'" (click)="selected.set(image)"
                    [attr.aria-label]="image.caption || ('Image {n}' | t: { n: $index + 1 })">
              @if (image.thumbUrl) {
                <img [src]="image.thumbUrl | asset" alt="" loading="lazy" />
              } @else if (image.status === 'pending') {
                <span class="state"><ui-loader size="sm" [label]="'Copie en cours…' | t" /></span>
              } @else {
                <span class="state" aria-hidden="true">⚠</span>
              }
              @if (image.portrait) {
                <ui-badge class="flag" tone="primary" pill icon="fa:user">{{ 'Portrait' | t }}</ui-badge>
              }
            </button>
          </li>
        }
      </ul>
      @if (page() < pages()) {
        <button uiButton variant="outline" (click)="load(page() + 1)">{{ 'Charger plus' | t }}</button>
      }
    } @else if (loading()) {
      <ui-loader [label]="'Chargement…' | t" />
    } @else {
      <p class="muted">{{ 'Aucune image pour le moment.' | t }}</p>
    }

    <ui-dialog [title]="selected()?.caption || ('Image' | t)" size="lg" [open]="selected() !== null" (closed)="selected.set(null)">
      @if (selected(); as img) {
        <div class="viewer">
          @if (img.fileUrl) {
            <img [src]="img.fileUrl | asset" [alt]="img.caption ?? ''" />
          } @else if (img.status === 'pending') {
            <ui-loader [label]="'Copie en cours…' | t" />
          } @else {
            <ui-alert tone="danger" [title]="'Copie impossible' | t">{{ img.error }}</ui-alert>
          }
        </div>
        <dl class="meta-list">
          <dt>{{ 'Source' | t }}</dt>
          <dd>
            {{ labels[img.source] | t }}
            @if (img.sourceUrl) { · <a [href]="img.sourceUrl" target="_blank" rel="noopener noreferrer">{{ 'page d’origine' | t }}</a> }
          </dd>
          @if (img.author) {
            <dt>{{ 'Auteur' | t }}</dt>
            <dd>{{ img.author }}</dd>
          }
          @if (img.license) {
            <dt>{{ 'Licence' | t }}</dt>
            <dd>
              @if (img.licenseUrl) { <a [href]="img.licenseUrl" target="_blank" rel="noopener noreferrer">{{ img.license }}</a> } @else { {{ img.license }} }
            </dd>
          }
          @if (img.width && img.height) {
            <dt>{{ 'Dimensions' | t }}</dt>
            <dd>{{ img.width }} × {{ img.height }}@if (img.size) { · {{ size(img.size) }} }</dd>
          }
        </dl>
        @if (canEdit()) {
          <ui-text-field name="caption" [label]="'Légende' | t" [maxLength]="500" [(ngModel)]="caption" />
        }
      }
      <footer uiDialogFooter>
        @if (selected(); as img) {
          @if (img.fileUrl) {
            <a uiButton variant="ghost" icon="fa:download" [href]="(img.fileUrl | asset) + '?download=1'">{{ 'Télécharger' | t }}</a>
          }
          @if (canEdit()) {
            <button uiButton variant="ghost" icon="fa:trash-can" [disabled]="busy()" (click)="remove(img)">{{ 'Supprimer' | t }}</button>
            @if (img.status === 'failed' && img.source !== 'upload') {
              <button uiButton variant="outline" icon="fa:rotate" [disabled]="busy()" (click)="retry(img)">{{ 'Réessayer' | t }}</button>
            }
            @if (img.status === 'ready' && !img.portrait) {
              <button uiButton variant="outline" icon="fa:user" [disabled]="busy()" (click)="setPortrait(img)">{{ 'Utiliser comme portrait' | t }}</button>
            }
            <button uiButton icon="fa:floppy-disk" [disabled]="busy() || (caption.trim() === (img.caption ?? ''))" (click)="saveCaption(img)">{{ 'Enregistrer' | t }}</button>
          }
        }
      </footer>
    </ui-dialog>

    @if (cleaning()) {
      <celeb-duplicates-dialog [sheetId]="sheet().id" (closed)="cleaning.set(false)" (removed)="cleaned($event)" />
    }
    @if (importing(); as source) {
      <celeb-gallery-import [source]="source" [sheet]="sheet()" [album]="albumId()" (closed)="importing.set(null)" (queued)="imported($event)" />
    }
  `,
  styles: `
    .head { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; justify-content: space-between; }
    .count { font-weight: normal; color: var(--ui-color-text-muted); }
    .actions { display: flex; flex-wrap: wrap; gap: .4rem; }
    .picker { display: none; }
    .album { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; margin-block: .5rem 1rem; }
    .album__select { flex: 1 1 16rem; max-inline-size: 28rem; }
    .grid { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: .5rem; grid-template-columns: repeat(auto-fill, minmax(8rem, 1fr)); }
    .tile { position: relative; display: block; inline-size: 100%; aspect-ratio: 1; padding: 0; border: 0; border-radius: .5rem; overflow: hidden; cursor: pointer;
      background: var(--ui-color-surface-muted, #222); }
    .tile img { inline-size: 100%; block-size: 100%; object-fit: cover; }
    .tile.failed { outline: 2px solid var(--ui-color-danger, #c33); }
    .state { display: grid; place-items: center; block-size: 100%; font-size: 1.5rem; }
    .flag { position: absolute; inset-block-start: .35rem; inset-inline-start: .35rem; }
    .viewer { display: grid; place-items: center; }
    .viewer img { max-inline-size: 100%; max-block-size: 65vh; object-fit: contain; border-radius: .5rem; }
    .meta-list { display: grid; grid-template-columns: max-content 1fr; gap: .25rem 1rem; margin: 1rem 0; font-size: .9rem; }
    .meta-list dt { color: var(--ui-color-text-muted); }
    .meta-list dd { margin: 0; overflow-wrap: anywhere; }
    .muted { color: var(--ui-color-text-muted); }
  `,
})
export class Gallery {
  private readonly api = inject(SheetsApi);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);
  private readonly destroyRef = inject(DestroyRef);
  private poll: ReturnType<typeof setTimeout> | null = null;
  /** Fin (horodatage) du rechargement de la galerie après le lancement d'un import d'album Immich. */
  private albumImportUntil = 0;

  readonly sheet = input.required<Sheet>();
  readonly status = input<SheetStatus | undefined>();
  readonly canEdit = input(false);
  /** Le portrait de la fiche a changé (nouvelle image, choix, suppression). */
  readonly portraitChange = output();

  protected readonly labels = IMAGE_SOURCES;
  protected readonly images = signal<readonly GalleryImage[]>([]);
  protected readonly total = signal(0);
  protected readonly page = signal(0);
  protected readonly pages = signal(1);
  protected readonly loading = signal(false);
  protected readonly uploading = signal(false);
  protected readonly busy = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly selected = signal<GalleryImage | null>(null);
  protected readonly importing = signal<RemoteSource | null>(null);
  protected caption = '';
  protected readonly notice = signal<string | null>(null);
  protected readonly cleaning = signal(false);
  /** Album Immich rattaché à la fiche ('' : aucun). */
  protected readonly albumId = linkedSignal(() => this.sheet().immichAlbumId ?? '');
  protected readonly albums = signal<readonly ImmichAlbum[] | null>(null);
  private albumsRequested = false;
  protected readonly linking = signal(false);
  protected readonly syncing = signal(false);
  protected readonly albumOptions = computed<UiSelectOption<string>[]>(() => {
    const albums = this.albums() ?? [];
    const current = this.albumId();
    const options: UiSelectOption<string>[] = [{ value: '', label: this.t('Aucun album') }, ...albums.map((a) => ({ value: a.id, label: a.name || a.id }))];
    if (current && !albums.some((a) => a.id === current)) {
      options.push({ value: current, label: this.albums() === null ? this.t('Chargement…') : this.t('Album introuvable dans Immich') });
    }
    return options;
  });

  /** Sources distantes proposées : TMDB si la fiche y est liée, et les plugins actifs auxquels le membre a accès. */
  protected readonly sources = computed<RemoteSource[]>(() => {
    const status = this.status();
    const list: RemoteSource[] = [];
    if (this.sheet().tmdbId) list.push('tmdb');
    if (status?.gallery.wikimedia) list.push('wikimedia');
    if (status?.gallery.openverse) list.push('openverse');
    if (status?.gallery.immich) list.push('immich');
    if (status?.gallery.downloader) list.push('downloader');
    return list;
  });

  constructor() {
    let current: string | null = null;
    effect(() => {
      const id = this.sheet().id;
      if (id !== current) {
        current = id;
        this.load(1);
      }
    });
    effect(() => {
      this.caption = this.selected()?.caption ?? '';
    });
    effect(() => {
      if (this.canEdit() && this.status()?.gallery.immich && !this.albumsRequested) {
        this.albumsRequested = true;
        this.api.immichAlbums().subscribe({ next: (a) => this.albums.set(a), error: () => this.albums.set([]) });
      }
    });
    this.destroyRef.onDestroy(() => this.stopPolling());
  }

  protected cleaned(count: number): void {
    this.cleaning.set(false);
    this.notice.set(this.t('{count} doublon(s) supprimé(s).', { count }));
    this.load(1);
    this.portraitChange.emit();
  }

  /** Rattache (ou détache) l'album Immich de la fiche. */
  protected linkAlbum(value: string | null): void {
    const previous = this.albumId();
    const albumId = value || null;
    this.albumId.set(albumId ?? '');
    this.linking.set(true);
    this.api.setImmichAlbum(this.sheet().id, albumId).subscribe({
      next: (r) => {
        this.linking.set(false);
        this.albumId.set(r.immichAlbumId ?? '');
      },
      error: (e: unknown) => {
        this.linking.set(false);
        this.albumId.set(previous);
        this.error.set(apiError(e, this.t('Impossible de rattacher l’album pour le moment.')));
      },
    });
  }

  /** Importe tout l'album : nouvelles photos, et celles modifiées dans Immich depuis leur import. */
  protected importAlbum(): void {
    this.syncing.set(true);
    this.notice.set(null);
    this.error.set(null);
    this.api.importImmichAlbum(this.sheet().id).subscribe({
      next: () => {
        this.syncing.set(false);
        this.notice.set(this.t('Import de l’album lancé en arrière-plan : les photos apparaissent dans la galerie au fil des copies.'));
        // Le worker crée les images quelques secondes plus tard : la galerie est relue pendant une minute.
        this.albumImportUntil = Date.now() + 60_000;
        this.schedulePolling();
      },
      error: (e: unknown) => {
        this.syncing.set(false);
        this.error.set(apiError(e, this.t('Import de l’album impossible pour le moment.')));
      },
    });
  }

  protected load(page: number): void {
    this.loading.set(true);
    this.api.images(this.sheet().id, page).subscribe({
      next: (result) => {
        const known = new Set(page === 1 ? [] : this.images().map((i) => i.id));
        this.images.set([...(page === 1 ? [] : this.images()), ...result.items.filter((i) => !known.has(i.id))]);
        this.total.set(result.total);
        this.page.set(result.page);
        this.pages.set(result.pages);
        this.loading.set(false);
        this.schedulePolling();
      },
      error: (e: unknown) => {
        this.loading.set(false);
        this.error.set(apiError(e, this.t('La galerie est indisponible pour le moment.')));
      },
    });
  }

  protected imported(count: number): void {
    this.importing.set(null);
    if (count > 0) this.load(1);
  }

  protected async upload(event: Event): Promise<void> {
    const field = event.target as HTMLInputElement;
    const files = Array.from(field.files ?? []);
    field.value = '';
    if (files.length === 0) return;
    this.uploading.set(true);
    const errors: string[] = [];
    for (const file of files.slice(0, 20)) {
      if (file.size > MAX_UPLOAD) {
        errors.push(this.t('{name} : image trop volumineuse (25 Mo au plus).', { name: file.name }));
        continue;
      }
      await new Promise<void>((resolve) => {
        this.api.upload(this.sheet().id, file, null).subscribe({
          next: () => resolve(),
          error: (e: unknown) => {
            errors.push(`${file.name} : ${apiError(e, this.t('envoi impossible.'))}`);
            resolve();
          },
        });
      });
    }
    this.uploading.set(false);
    if (errors.length > 0) this.error.set(errors.join(' '));
    this.load(1);
    this.portraitChange.emit();
  }

  protected saveCaption(image: GalleryImage): void {
    this.busy.set(true);
    this.api.caption(image.id, this.caption.trim() || null).subscribe({
      next: (updated) => {
        this.busy.set(false);
        this.replace(updated);
        this.selected.set(updated);
      },
      error: (e: unknown) => this.fail(e),
    });
  }

  protected setPortrait(image: GalleryImage): void {
    this.busy.set(true);
    this.api.portrait(this.sheet().id, image.id).subscribe({
      next: () => {
        this.busy.set(false);
        this.images.update((list) => list.map((i) => ({ ...i, portrait: i.id === image.id })));
        this.selected.set({ ...image, portrait: true });
        this.portraitChange.emit();
      },
      error: (e: unknown) => this.fail(e),
    });
  }

  protected retry(image: GalleryImage): void {
    this.busy.set(true);
    this.api.retry(image.id).subscribe({
      next: (updated) => {
        this.busy.set(false);
        this.replace(updated);
        this.selected.set(null);
        this.schedulePolling();
      },
      error: (e: unknown) => this.fail(e),
    });
  }

  protected remove(image: GalleryImage): void {
    this.busy.set(true);
    this.api.removeImage(image.id).subscribe({
      next: () => {
        this.busy.set(false);
        this.selected.set(null);
        this.images.update((list) => list.filter((i) => i.id !== image.id));
        this.total.update((n) => Math.max(0, n - 1));
        if (image.portrait) this.portraitChange.emit();
      },
      error: (e: unknown) => this.fail(e),
    });
  }

  protected size(bytes: number): string {
    return bytes >= 1048576 ? `${this.i18n.number(bytes / 1048576, { maximumFractionDigits: 1 })} Mo` : `${this.i18n.number(Math.ceil(bytes / 1024))} ko`;
  }

  private replace(image: GalleryImage): void {
    this.images.update((list) => list.map((i) => (i.id === image.id ? image : i)));
  }

  private fail(error: unknown): void {
    this.busy.set(false);
    this.error.set(apiError(error, this.t('Action impossible pour le moment.')));
  }

  /** Copies en cours : la première page est rechargée toutes les 3 s jusqu'à ce qu'elles soient terminées. */
  private schedulePolling(): void {
    this.stopPolling();
    if (!this.images().some((i) => i.status === 'pending') && Date.now() > this.albumImportUntil) return;
    this.poll = setTimeout(() => {
      this.poll = null;
      const hadPortrait = this.images().some((i) => i.portrait);
      this.api.images(this.sheet().id, 1).subscribe({
        next: (result) => {
          const fresh = new Map(result.items.map((i) => [i.id, i]));
          const known = new Set(this.images().map((i) => i.id));
          this.images.set([...result.items.filter((i) => !known.has(i.id)), ...this.images().map((i) => fresh.get(i.id) ?? i)]);
          this.total.set(result.total);
          if (!hadPortrait && this.images().some((i) => i.portrait)) this.portraitChange.emit();
          this.schedulePolling();
        },
        error: () => this.schedulePolling(),
      });
    }, 3000);
  }

  private stopPolling(): void {
    if (this.poll !== null) clearTimeout(this.poll);
    this.poll = null;
  }
}
