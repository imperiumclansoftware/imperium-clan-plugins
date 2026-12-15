import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { UiAlert, UiBadge, UiButton, UiCard, UiIcon, UiLoader, UiSelect, UiSelectOption, UiTextField } from 'ic-angular-uikit';
import { I18n, IccDatePipe, TranslatePipe } from 'icc-sdk';
import { AccountListing, AccountPost, DOMAIN, DownloaderApi, DownloaderStatus, MediaDownload, PlatformId, apiUrl } from './api';
import { MediaViewer, ViewerItem } from './media-viewer';

/** Compte à afficher dès l'ouverture : lien du profil ou @nom, plateforme ('' : d'après le lien). */
export interface BrowseQuery {
  readonly account: string;
  readonly platform: PlatformId | '';
}

/**
 * Publications récentes d'un compte public (profil Instagram / TikTok, chaîne YouTube, page Facebook) : vignettes,
 * aperçu en plein fenêtre, lien vers la publication et ajout à la bibliothèque, publication par publication.
 */
@Component({
  selector: 'dl-account-browser',
  imports: [FormsModule, TranslatePipe, IccDatePipe, MediaViewer, UiAlert, UiBadge, UiButton, UiCard, UiIcon, UiLoader, UiSelect, UiTextField],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ui-card appearance="outlined">
      <form class="form" (ngSubmit)="search()">
        <ui-text-field class="account" name="account" prefixIcon="fa:user" clearable required
                       [label]="'Compte' | t" [placeholder]="'https://www.instagram.com/nom/ ou @nom' | t"
                       [hint]="'Lien du profil ou de la chaîne, ou @nom avec la plateforme choisie.' | t"
                       [(ngModel)]="account" [disabled]="loading()" />
        <ui-select class="platform" name="platform" [label]="'Plateforme' | t" [options]="platformOptions()" [(ngModel)]="platform" />
        <div class="form__actions">
          <button uiButton type="submit" icon="fa:magnifying-glass" [loading]="loading() && posts().length === 0" [disabled]="account().trim() === ''">
            {{ 'Afficher les publications' | t }}
          </button>
        </div>
      </form>
    </ui-card>

    @if (error(); as e) {
      <ui-alert tone="danger" dismissible (dismissed)="error.set(null)">
        {{ e.text }}
        @if (e.detail) {
          <details class="detail"><summary>{{ 'Détail technique' | t }}</summary><pre>{{ e.detail }}</pre></details>
        }
      </ui-alert>
    }
    @if (notice(); as n) {
      <ui-alert tone="success" dismissible (dismissed)="notice.set(null)">{{ n }}</ui-alert>
    }

    @if (listing(); as l) {
      <header class="account-head">
        <ui-badge appearance="outline" pill>{{ platformLabel(l.account.platform) }}</ui-badge>
        <h2>{{ l.account.title ?? l.account.name }}</h2>
        @if (l.account.title) { <span class="muted">{{ l.account.name }}</span> }
        <span class="spacer"></span>
        <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="l.account.url" target="_blank" rel="noopener noreferrer nofollow">
          {{ 'Voir le compte' | t }}
        </a>
      </header>

      <ul class="grid" aria-live="polite">
        @for (p of posts(); track p.id) {
          <li class="post">
            <button type="button" class="thumb" [disabled]="!p.thumbnail" (click)="open(p)"
                    [attr.aria-label]="'Aperçu de la publication {title}' | t: { title: label(p) }">
              @if (p.thumbnail) {
                <img [src]="thumbnail(p)" alt="" loading="lazy" decoding="async" />
              } @else {
                <span class="thumb__empty muted">{{ 'Pas d’aperçu' | t }}</span>
              }
              <span class="thumb__badges">
                @if (p.kind === 'video') {
                  <span class="chip"><ui-icon name="fa:video" />{{ p.duration !== null ? duration(p.duration) : ('Vidéo' | t) }}</span>
                }
                @if (p.count > 1) { <span class="chip"><ui-icon name="fa:image" />{{ p.count }}</span> }
              </span>
            </button>
            <p class="post__title" [title]="p.title ?? ''">{{ p.title || ('Sans légende' | t) }}</p>
            <div class="post__bar">
              @if (p.date) { <time class="muted small" [attr.datetime]="p.date">{{ p.date | iccDate: 'date' }}</time> }
              <span class="spacer"></span>
              <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="p.url" target="_blank" rel="noopener noreferrer nofollow"
                 [attr.aria-label]="'Voir la publication' | t"></a>
            </div>
            <div class="post__action">
              @if (queued().has(p.url)) {
                <ui-badge tone="success" pill icon="fa:check">{{ 'Ajoutée' | t }}</ui-badge>
              } @else {
                <button uiButton variant="outline" size="sm" icon="fa:download" [disabled]="!p.downloadable" [loading]="pending().has(p.url)"
                        (click)="download(p)" [attr.aria-label]="'Télécharger la publication {title}' | t: { title: label(p) }">
                  {{ 'Télécharger' | t }}
                </button>
              }
            </div>
          </li>
        } @empty {
          @if (!loading()) { <li class="muted empty">{{ 'Aucune publication publique trouvée sur ce compte.' | t }}</li> }
        }
      </ul>
    }

    @if (loading()) {
      <ui-loader [label]="'Lecture du compte… (jusqu’à une minute)' | t" />
    } @else if (listing()?.hasMore) {
      <button uiButton variant="outline" class="more" (click)="loadMore()">{{ 'Publications plus anciennes' | t }}</button>
    }

    @if (viewing() !== null) {
      <dl-media-viewer [items]="viewerItems()" [index]="viewing() ?? 0" (indexChange)="viewing.set($event)" (closed)="viewing.set(null)" />
    }
  `,
  styles: `
    :host { display: flex; flex-direction: column; gap: 1rem; }
    .form { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr) minmax(10rem, 14rem); align-items: start; }
    .form__actions { grid-column: 1 / -1; display: flex; gap: .5rem; }
    @media (max-width: 40rem) { .form { grid-template-columns: 1fr; } }
    .account-head { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
    .account-head h2 { margin: 0; font-size: 1.15rem; }
    .spacer { flex: 1; }
    .muted { color: var(--ui-color-text-muted); }
    .small { font-size: .8rem; }
    .grid { list-style: none; margin: 0; padding: 0; display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(min(100%, 14rem), 1fr)); }
    .post { display: flex; flex-direction: column; gap: .35rem; min-inline-size: 0; }
    .thumb { position: relative; display: block; padding: 0; border: 0; aspect-ratio: 1; overflow: hidden; cursor: zoom-in;
             border-radius: var(--ui-radius-md, .5rem); background: var(--ui-color-surface-sunken, #0003); }
    .thumb:disabled { cursor: default; }
    .thumb:focus-visible { outline: 2px solid var(--ui-color-primary); outline-offset: 2px; }
    .thumb img { display: block; inline-size: 100%; block-size: 100%; object-fit: cover; }
    .thumb__empty { display: grid; place-items: center; block-size: 100%; font-size: .85rem; }
    .thumb__badges { position: absolute; inset-block-end: .4rem; inset-inline-end: .4rem; display: flex; gap: .25rem; }
    .post__title { margin: 0; min-block-size: 2.7em; font-size: .85rem; line-height: 1.35; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .post__bar { display: flex; align-items: center; gap: .25rem; min-block-size: 2rem; }
    .post__action { display: flex; }
    .post__action > * { flex: 1; }
    .chip { display: inline-flex; align-items: center; gap: .25rem; padding: .1rem .45rem; border-radius: 999px; font-size: .75rem;
            background: rgb(0 0 0 / .72); color: #fff; }
    .empty { grid-column: 1 / -1; }
    .more { align-self: center; }
    .detail pre { white-space: pre-wrap; overflow-wrap: anywhere; font-size: .75rem; margin: .5rem 0 0; }
  `,
})
export class AccountBrowser implements OnInit {
  private readonly api = inject(DownloaderApi);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);

  readonly status = input.required<DownloaderStatus>();
  /** Publication envoyée dans la file : la page l'ajoute à la bibliothèque. */
  readonly queuedDownload = output<MediaDownload>();
  /** Compte recherché à l'ouverture (lien depuis un autre plugin). */
  readonly initial = input<BrowseQuery | null>(null);

  protected readonly account = signal('');
  protected readonly platform = signal<PlatformId | ''>('');
  protected readonly listing = signal<AccountListing | null>(null);
  protected readonly posts = signal<readonly AccountPost[]>([]);
  protected readonly loading = signal(false);
  protected readonly error = signal<{ readonly text: string; readonly detail: string | null } | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly pending = signal<ReadonlySet<string>>(new Set());
  protected readonly queued = signal<ReadonlySet<string>>(new Set());
  protected readonly viewing = signal<number | null>(null);
  /** Compte et plateforme de la dernière recherche réussie : « plus anciennes » reste sur ce compte. */
  private query: { readonly account: string; readonly platform: PlatformId | '' } | null = null;

  protected readonly platformOptions = computed<UiSelectOption<PlatformId | ''>[]>(() => [
    { value: '', label: this.t('D’après le lien') },
    ...this.status().platforms.map((p) => ({ value: p.id, label: p.label })),
  ]);
  /** Aperçu plein fenêtre : la vignette de chaque publication qui en a une (les médias ne sont pas téléchargés). */
  private readonly previewable = computed(() => this.posts().filter((p) => p.thumbnail !== null));
  protected readonly viewerItems = computed<ViewerItem[]>(() => this.previewable().map((p) => ({
    id: p.id,
    name: this.label(p),
    kind: 'image',
    src: apiUrl(p.thumbnail ?? ''),
    download: null,
    size: null,
    link: p.url,
  })));

  ngOnInit(): void {
    const initial = this.initial();
    if (initial) {
      this.account.set(initial.account);
      this.platform.set(this.status().platforms.some((p) => p.id === initial.platform) ? initial.platform : '');
      this.search();
    }
  }

  protected search(): void {
    const account = this.account().trim();
    if (!account || this.loading()) {
      return;
    }
    this.query = { account, platform: this.platform() };
    this.listing.set(null);
    this.posts.set([]);
    this.fetch(1);
  }

  protected loadMore(): void {
    const page = this.listing()?.page;
    if (page !== undefined && !this.loading()) {
      this.fetch(page + 1);
    }
  }

  protected open(post: AccountPost): void {
    const index = this.previewable().indexOf(post);
    if (index >= 0) {
      this.viewing.set(index);
    }
  }

  protected download(post: AccountPost): void {
    if (this.pending().has(post.url)) {
      return;
    }
    this.pending.update((s) => new Set(s).add(post.url));
    const release = (): void => this.pending.update((s) => { const next = new Set(s); next.delete(post.url); return next; });
    this.api.create(post.url, 'media').subscribe({
      next: (created) => {
        release();
        this.queued.update((s) => new Set(s).add(post.url));
        this.notice.set(this.t('Publication ajoutée à votre bibliothèque.'));
        this.queuedDownload.emit(created);
      },
      error: (e: unknown) => { release(); this.fail(e); },
    });
  }

  protected thumbnail(post: AccountPost): string {
    return post.thumbnail ? apiUrl(post.thumbnail) : '';
  }

  protected label(post: AccountPost): string {
    return post.title ?? this.t('Publication {platform}', { platform: this.platformLabel(this.listing()?.account.platform ?? 'instagram') });
  }

  protected platformLabel(id: PlatformId): string {
    return this.status().platforms.find((p) => p.id === id)?.label ?? id;
  }

  protected duration(seconds: number): string {
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    const s = String(seconds % 60).padStart(2, '0');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
  }

  private fetch(page: number): void {
    const query = this.query;
    if (!query) {
      return;
    }
    this.loading.set(true);
    this.error.set(null);
    this.api.browse(query.account, query.platform, page).subscribe({
      next: (listing) => {
        this.loading.set(false);
        this.listing.set(listing);
        this.posts.update((list) => (page === 1 ? listing.posts : [...list, ...listing.posts.filter((p) => !list.some((x) => x.id === p.id))]));
      },
      error: (e: unknown) => { this.loading.set(false); this.fail(e); },
    });
  }

  private fail(error: unknown): void {
    const body = error instanceof HttpErrorResponse ? (error.error as { error?: unknown; detail?: unknown } | null) : null;
    this.error.set({
      text: typeof body?.error === 'string' ? body.error : this.t('Une erreur est survenue. Réessayez plus tard.'),
      detail: typeof body?.detail === 'string' ? body.detail : null,
    });
  }
}
