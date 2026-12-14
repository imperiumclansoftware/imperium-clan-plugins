import { ChangeDetectionStrategy, Component, DestroyRef, computed, effect, inject, input, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { UiAlert, UiBadge, UiButton, UiDialog, UiLoader } from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { DOMAIN, IMAGE_TYPES, ImageType, MediaApi, MediaImage, MediaVideo, VIDEO_TYPES } from './api';
import { AssetPipe } from './asset';
import { errorMessage } from './item-form';

const POLL_MS = 4000;

/** Onglet « Médias » d'une fiche : images TMDB copiées localement (par type) et vidéos (liens externes). */
@Component({
  selector: 'media-files',
  imports: [AssetPipe, TranslatePipe, UiAlert, UiBadge, UiButton, UiDialog, UiLoader],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (files.error(); as e) {
      <ui-alert tone="danger">{{ message(e) }}</ui-alert>
    } @else if (files.value(); as f) {
      @if (f.pending > 0) {
        <p class="progress"><ui-loader size="sm" /> {{ '{count} images en cours de copie depuis TMDB…' | t: { count: f.pending } }}</p>
      }
      @for (group of groups(); track group.type) {
        <section>
          <h3>{{ group.label | t }} <small class="muted">({{ group.images.length }})</small></h3>
          <ul class="grid" [class]="group.type">
            @for (img of group.images; track img.id) {
              <li>
                @if (img.status === 'ready') {
                  <button type="button" class="thumb" (click)="open(group.type, $index)" [attr.aria-label]="'Agrandir' | t">
                    <img [src]="img.thumbUrl | asset" alt="" loading="lazy" />
                  </button>
                } @else {
                  <span class="thumb placeholder" [class.failed]="img.status === 'failed'">
                    @if (img.status === 'failed') { {{ 'Copie impossible' | t }} } @else { {{ 'Copie…' | t }} }
                  </span>
                }
                @if (img.language) { <span class="lang">{{ img.language.toUpperCase() }}</span> }
              </li>
            }
          </ul>
        </section>
      }

      <section>
        <h3>{{ 'Vidéos' | t }} <small class="muted">({{ f.videos.length }})</small></h3>
        @if (f.videos.length > 0) {
          <ul class="videos">
            @for (v of f.videos; track v.site + v.key) {
              <li>
                <a [href]="videoUrl(v)" target="_blank" rel="noopener noreferrer">
                  <span class="play" aria-hidden="true">▶</span>
                  <span class="vtext">
                    <strong>{{ v.name }}</strong>
                    <small class="muted">
                      {{ videoType(v.type) | t }} · {{ v.site }}@if (v.language) { · {{ v.language.toUpperCase() }} }@if (v.publishedAt) { · {{ date(v.publishedAt) }} }
                    </small>
                  </span>
                  @if (v.official) { <ui-badge tone="primary" pill>{{ 'Officielle' | t }}</ui-badge> }
                </a>
              </li>
            }
          </ul>
          <p class="muted small">{{ 'Les vidéos s’ouvrent sur le site qui les héberge.' | t }}</p>
        } @else {
          <p class="muted">{{ 'Aucune vidéo.' | t }}</p>
        }
      </section>

      @if (empty()) {
        <p class="muted">{{ 'Aucune image : actualisez la fiche depuis TMDB pour récupérer ses images.' | t }}</p>
      }

      <ui-dialog [title]="viewerTitle()" size="lg" [open]="viewer() !== null" (closed)="viewer.set(null)">
        @if (viewed(); as img) {
          <figure class="viewer">
            <img [src]="img.fileUrl | asset" alt="" />
            <figcaption class="muted small">
              @if (img.width && img.height) { {{ img.width }} × {{ img.height }} px }
              @if (img.language) { · {{ img.language.toUpperCase() }} }
              · TMDB
            </figcaption>
          </figure>
          <div class="nav">
            <button uiButton variant="ghost" icon="media:chevron-left" [disabled]="!canMove(-1)" (click)="move(-1)">{{ 'Précédente' | t }}</button>
            <a uiButton variant="ghost" icon="lucide:download" [href]="img.fileUrl | asset" download>{{ 'Télécharger' | t }}</a>
            <button uiButton variant="ghost" icon="media:chevron-right" [disabled]="!canMove(1)" (click)="move(1)">{{ 'Suivante' | t }}</button>
          </div>
        }
      </ui-dialog>
    } @else {
      <ui-loader [label]="'Chargement…' | t" />
    }
  `,
  styles: `
    section { margin-block: 1rem 1.5rem; }
    h3 { margin: 0 0 .5rem; }
    .progress { display: flex; gap: .5rem; align-items: center; }
    .grid { list-style: none; margin: 0; padding: 0; display: grid; gap: .75rem; }
    .grid.backdrop { grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr)); }
    .grid.poster { grid-template-columns: repeat(auto-fill, minmax(9rem, 1fr)); }
    .grid.logo { grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr)); }
    .grid li { position: relative; min-inline-size: 0; }
    .thumb { display: block; inline-size: 100%; padding: 0; border: 0; border-radius: .5rem; overflow: hidden; cursor: zoom-in; background: var(--ui-color-surface-muted, #222); }
    .thumb img { display: block; inline-size: 100%; block-size: 100%; object-fit: cover; transition: transform .2s; }
    .thumb:hover img, .thumb:focus-visible img { transform: scale(1.03); }
    .backdrop .thumb { aspect-ratio: 16 / 9; }
    .poster .thumb { aspect-ratio: 2 / 3; }
    .logo .thumb { aspect-ratio: 16 / 9; }
    .logo .thumb img { object-fit: contain; padding: .75rem; box-sizing: border-box; background: repeating-conic-gradient(#3333 0 25%, #0000 0 50%) 50% / 1rem 1rem; }
    .placeholder { display: grid; place-items: center; font-size: .8rem; color: var(--ui-color-text-muted); cursor: default; }
    .placeholder.failed { color: var(--ui-color-danger, #e66); }
    .lang { position: absolute; inset-block-start: .35rem; inset-inline-end: .35rem; padding: 0 .35rem; border-radius: .25rem; font-size: .7rem; background: #000a; color: #fff; }
    .videos { list-style: none; margin: 0; padding: 0; display: grid; gap: .5rem; grid-template-columns: repeat(auto-fill, minmax(18rem, 1fr)); }
    .videos a { display: flex; gap: .75rem; align-items: center; padding: .6rem .75rem; border: 1px solid var(--ui-color-border, #444); border-radius: .5rem; color: inherit; text-decoration: none; }
    .videos a:hover { border-color: var(--ui-color-primary, #888); }
    .play { display: grid; place-items: center; flex: none; inline-size: 2.25rem; block-size: 2.25rem; border-radius: 50%; background: var(--ui-color-primary, #555); color: #fff; font-size: .85rem; }
    .vtext { display: grid; min-inline-size: 0; flex: 1; }
    .vtext strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .viewer { margin: 0; display: grid; gap: .5rem; justify-items: center; }
    .viewer img { max-inline-size: 100%; max-block-size: 70vh; object-fit: contain; border-radius: .5rem; }
    .nav { display: flex; justify-content: space-between; gap: .5rem; margin-block-start: .5rem; }
    .muted { color: var(--ui-color-text-muted); }
    .small { font-size: .8rem; }
  `,
})
export class MediaFilesTab {
  private readonly api = inject(MediaApi);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);

  readonly itemId = input.required<string>();

  protected readonly files = rxResource({ params: () => this.itemId(), stream: ({ params }) => this.api.media(params) });
  protected readonly viewer = signal<{ type: ImageType; index: number } | null>(null);

  protected readonly groups = computed(() => {
    const images = this.files.value()?.images ?? [];
    return IMAGE_TYPES.map((t) => ({ ...t, images: images.filter((i) => i.type === t.type) })).filter((g) => g.images.length > 0);
  });
  protected readonly empty = computed(() => this.groups().length === 0);
  /** Images prêtes du type affiché dans la visionneuse. */
  private readonly viewerImages = computed<readonly MediaImage[]>(() => {
    const v = this.viewer();
    return v ? (this.files.value()?.images ?? []).filter((i) => i.type === v.type && i.status === 'ready') : [];
  });
  protected readonly viewed = computed(() => {
    const v = this.viewer();
    return v ? (this.viewerImages()[v.index] ?? null) : null;
  });
  protected readonly viewerTitle = computed(() => {
    const v = this.viewer();
    const label = IMAGE_TYPES.find((t) => t.type === v?.type)?.label ?? '';
    return v ? `${this.t(label)} · ${v.index + 1} / ${this.viewerImages().length}` : '';
  });

  constructor() {
    // Copie en cours : actualisation périodique jusqu'à ce que toutes les images soient traitées.
    let timer: ReturnType<typeof setTimeout> | undefined;
    effect(() => {
      clearTimeout(timer);
      if ((this.files.value()?.pending ?? 0) > 0) timer = setTimeout(() => this.files.reload(), POLL_MS);
    });
    inject(DestroyRef).onDestroy(() => clearTimeout(timer));
  }

  /** Index parmi les images prêtes du même type (celles en attente ne s'ouvrent pas). */
  protected open(type: ImageType, index: number): void {
    const all = (this.files.value()?.images ?? []).filter((i) => i.type === type);
    const target = all[index];
    const ready = all.filter((i) => i.status === 'ready');
    this.viewer.set({ type, index: Math.max(0, ready.indexOf(target)) });
  }

  protected canMove(step: number): boolean {
    const v = this.viewer();
    const next = (v?.index ?? 0) + step;
    return v !== null && next >= 0 && next < this.viewerImages().length;
  }

  protected move(step: number): void {
    const v = this.viewer();
    if (v && this.canMove(step)) this.viewer.set({ ...v, index: v.index + step });
  }

  protected videoUrl(v: MediaVideo): string {
    return v.site === 'Vimeo' ? `https://vimeo.com/${encodeURIComponent(v.key)}` : `https://www.youtube.com/watch?v=${encodeURIComponent(v.key)}`;
  }

  protected videoType(type: string): string {
    return VIDEO_TYPES[type] ?? type;
  }

  protected date(value: string): string {
    return this.i18n.date(`${value}T12:00:00`, 'date');
  }

  protected message(error: unknown): string {
    return errorMessage(error, this.t('Médias indisponibles pour le moment.'));
  }
}
