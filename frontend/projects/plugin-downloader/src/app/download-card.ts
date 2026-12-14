import { ChangeDetectionStrategy, Component, computed, inject, input, output, signal } from '@angular/core';
import { UiAlert, UiBadge, UiButton, UiCard } from 'ic-angular-uikit';
import { I18n, IccDatePipe, TranslatePipe } from 'icc-sdk';
import { MediaDownload, MediaFile, PLATFORM_LABELS, STATUSES, fileUrl } from './api';
import { formatBytes } from './format';
import { MediaViewer, fileItems } from './media-viewer';

export type CardAction = 'cancel' | 'retry' | 'delete';

/** Un téléchargement : état, avancement, aperçus des médias et actions. */
@Component({
  selector: 'dl-download-card',
  imports: [TranslatePipe, IccDatePipe, MediaViewer, UiAlert, UiBadge, UiButton, UiCard],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @let d = download();
    <ui-card appearance="outlined" class="card">
      <header class="top">
        <ui-badge appearance="outline" pill>{{ platformLabel() }}</ui-badge>
        <ui-badge [tone]="status().tone" pill [dot]="d.status === 'running'">{{ status().label | t }}</ui-badge>
        @if (d.mode === 'audio') {
          <ui-badge appearance="outline" pill icon="lucide:music">{{ 'Audio' | t }}</ui-badge>
        }
        <span class="spacer"></span>
        <time class="muted" [attr.datetime]="d.createdAt">{{ d.createdAt | iccDate: 'short' }}</time>
      </header>

      <h3 class="title">{{ d.title || ('Publication {platform}' | t: { platform: platformLabel() }) }}</h3>
      <p class="meta">
        @if (d.author) { <span>{{ d.author }}</span> · }
        <a [href]="d.url" target="_blank" rel="noopener noreferrer nofollow" class="source">{{ 'Voir la publication' | t }}</a>
        @if (d.owner) { · <span>{{ 'Membre : {name}' | t: { name: d.owner } }}</span> }
        @if (d.status === 'done') { · <span>{{ size(d.totalSize) }}</span> }
      </p>

      @if (d.status === 'running' || d.status === 'queued') {
        <progress class="progress" max="100" [attr.value]="d.progress ?? null"
                  [attr.aria-label]="'Avancement du téléchargement' | t"></progress>
        <p class="muted small">
          @if (d.status === 'queued') {
            {{ 'En file d’attente…' | t }}
          } @else if (d.progress !== null) {
            {{ '{percent} % téléchargés' | t: { percent: d.progress } }}
          } @else {
            {{ 'Téléchargement en cours…' | t }}
          }
        </p>
      }

      @if (d.error) {
        <ui-alert tone="danger">
          {{ d.error }}
          @if (d.errorDetail) {
            <details class="detail"><summary>{{ 'Détail technique' | t }}</summary><pre>{{ d.errorDetail }}</pre></details>
          }
        </ui-alert>
      }

      @if (d.files.length > 0) {
        <ul class="files" [class.single]="d.files.length === 1">
          @for (f of d.files; track f.id; let i = $index) {
            <li class="file">
              @switch (f.kind) {
                @case ('image') {
                  <button type="button" class="thumb" (click)="viewing.set(i)" [attr.aria-label]="'Afficher {name} en plein écran' | t: { name: f.name }">
                    <img [src]="inline(f)" [alt]="f.name" loading="lazy" decoding="async" />
                  </button>
                }
                @case ('video') { <video [src]="inline(f)" controls preload="metadata" playsinline [attr.aria-label]="f.name"></video> }
                @case ('audio') { <audio [src]="inline(f)" controls preload="none" [attr.aria-label]="f.name"></audio> }
              }
              <div class="file__bar">
                <span class="file__name" [title]="f.name">{{ f.name }}</span>
                <span class="muted small">{{ size(f.size) }}</span>
                <button uiButton variant="ghost" size="sm" icon="dl:maximize-2" (click)="viewing.set(i)"
                        [attr.aria-label]="'Afficher {name} en plein écran' | t: { name: f.name }"></button>
                <a uiButton variant="ghost" size="sm" icon="lucide:download" [href]="attachment(f)" [attr.download]="f.name"
                   [attr.aria-label]="'Télécharger {name}' | t: { name: f.name }"></a>
                @if (d.files.length > 1 && d.status === 'done') {
                  <button uiButton variant="ghost" size="sm" icon="lucide:trash-2" [disabled]="busy()" (click)="deleteFile.emit(f)"
                          [attr.aria-label]="'Retirer {name} de cette publication' | t: { name: f.name }"></button>
                }
              </div>
            </li>
          }
        </ul>
        @if (viewing() !== null) {
          <dl-media-viewer [items]="viewerItems()" [index]="viewing() ?? 0" (indexChange)="viewing.set($event)" (closed)="viewing.set(null)" />
        }
        @if (d.expiresAt) {
          <p class="muted small">{{ 'Conservé jusqu’au {date}.' | t: { date: expires() } }}</p>
        }
      }

      <footer class="actions">
        @if (d.status === 'queued' || d.status === 'running') {
          <button uiButton variant="outline" size="sm" icon="lucide:x" [loading]="busy()" (click)="action.emit('cancel')">{{ 'Annuler' | t }}</button>
        }
        @if (d.status === 'failed' || d.status === 'cancelled') {
          <button uiButton variant="outline" size="sm" icon="lucide:refresh-cw" [loading]="busy()" (click)="action.emit('retry')">{{ 'Réessayer' | t }}</button>
        }
        @if (d.status !== 'running') {
          <button uiButton variant="ghost" size="sm" icon="lucide:trash-2" [disabled]="busy()" (click)="action.emit('delete')">{{ 'Supprimer' | t }}</button>
        }
      </footer>
    </ui-card>
  `,
  styles: `
    :host { display: block; }
    .card { display: flex; flex-direction: column; gap: .5rem; }
    .top { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; }
    .spacer { flex: 1; }
    .title { margin: .25rem 0 0; font-size: 1rem; line-height: 1.35; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .meta { margin: 0; color: var(--ui-color-text-muted); font-size: .85rem; overflow-wrap: anywhere; }
    .source { color: inherit; }
    .muted { color: var(--ui-color-text-muted); }
    .small { font-size: .8rem; margin: 0; }
    .progress { inline-size: 100%; block-size: .5rem; accent-color: var(--ui-color-primary); }
    .files { list-style: none; margin: .25rem 0 0; padding: 0; display: grid; gap: .5rem; grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr)); }
    .files.single { grid-template-columns: 1fr; }
    .file { display: flex; flex-direction: column; gap: .25rem; min-inline-size: 0; }
    .thumb { display: block; padding: 0; border: 0; background: none; cursor: zoom-in; border-radius: var(--ui-radius-md, .5rem); }
    .thumb img { display: block; }
    .thumb:focus-visible { outline: 2px solid var(--ui-color-primary); outline-offset: 2px; }
    .file img, .file video { inline-size: 100%; max-block-size: 22rem; object-fit: contain; border-radius: var(--ui-radius-md, .5rem); background: var(--ui-color-surface-sunken, #0003); }
    .files:not(.single) .file img, .files:not(.single) .file video { aspect-ratio: 1; object-fit: cover; }
    .file audio { inline-size: 100%; }
    .file__bar { display: flex; align-items: center; gap: .2rem; min-inline-size: 0; }
    .file__name { flex: 1; min-inline-size: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .8rem; }
    .detail pre { white-space: pre-wrap; overflow-wrap: anywhere; font-size: .75rem; margin: .5rem 0 0; }
    .actions { display: flex; flex-wrap: wrap; gap: .5rem; justify-content: flex-end; }
  `,
})
export class DownloadCard {
  private readonly i18n = inject(I18n);

  readonly download = input.required<MediaDownload>();
  readonly busy = input(false);
  readonly action = output<CardAction>();
  /** Retrait d'un média d'une publication qui en compte plusieurs (confirmé par la page). */
  readonly deleteFile = output<MediaFile>();

  /** Index du média affiché dans la visionneuse plein fenêtre (null : fermée). */
  protected readonly viewing = signal<number | null>(null);

  protected readonly status = computed(() => STATUSES[this.download().status]);
  protected readonly platformLabel = computed(() => PLATFORM_LABELS[this.download().platform]);
  protected readonly viewerItems = computed(() => fileItems(this.download().files));
  protected readonly expires = computed(() => this.i18n.date(this.download().expiresAt, 'date'));

  protected inline(file: MediaFile): string {
    return fileUrl(file, true);
  }

  protected attachment(file: MediaFile): string {
    return fileUrl(file);
  }

  protected size(bytes: number): string {
    return formatBytes(bytes, this.i18n.locale());
  }
}

