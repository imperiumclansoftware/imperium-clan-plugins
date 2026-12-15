import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, effect, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute } from '@angular/router';
import {
  UiAlert, UiBadge, UiButton, UiCard, UiDialog, UiDialogFooter, UiLoader, UiRadio, UiRadioGroup, UiTab, UiTabs, UiTextField,
} from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { Observable } from 'rxjs';
import { AccountBrowser, BrowseQuery } from './account-browser';
import { CardAction, DownloadCard } from './download-card';
import { MediaFile } from './api';
import { AccountFilter, DOMAIN, DownloadPage, DownloaderApi, DownloaderStatus, MediaDownload, Mode, PERMISSIONS, PLATFORM_IDS, PLATFORM_LABELS, PlatformId } from './api';
import { formatBytes } from './format';

type Scope = 'mine' | 'all';

const PAGE_SIZE = 20;
/** Actualisation tant qu'un téléchargement visible est en attente ou en cours. */
const POLL_MS = 3000;

/** Accueil du plugin : ajout d'un lien, bibliothèque du membre et, pour les gestionnaires, tous les téléchargements. */
@Component({
  selector: 'dl-downloads-page',
  imports: [
    FormsModule, TranslatePipe, UiAlert, UiBadge, UiButton, UiCard, UiDialog, UiDialogFooter, UiLoader, UiRadio, UiRadioGroup, UiTab, UiTabs,
    UiTextField, AccountBrowser, DownloadCard,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <header class="head">
      <h1>{{ 'Téléchargements' | t }}</h1>
      @if (status(); as s) {
        <div class="usage" [attr.aria-label]="'Espace utilisé' | t">
          <span>{{ '{used} utilisés sur {quota}' | t: { used: size(s.usedBytes), quota: size(s.quotaBytes) } }}</span>
          <progress max="100" [value]="usagePercent()"></progress>
        </div>
      }
    </header>

    @if (notice(); as n) {
      <ui-alert [tone]="n.tone" dismissible (dismissed)="notice.set(null)">{{ n.text }}</ui-alert>
    }

    @if (status(); as s) {
      <ui-tabs [ariaLabel]="'Vues' | t" [selectedIndex]="view() === 'library' ? 0 : 1" (selectedIndexChange)="view.set($event === 0 ? 'library' : 'browse')">
        <ui-tab [label]="'Bibliothèque' | t" icon="fa:download" />
        <ui-tab [label]="'Parcourir un compte' | t" icon="fa:users" />
      </ui-tabs>
    }

    @if (view() === 'browse' && status(); as s) {
      <dl-account-browser [status]="s" [initial]="browseQuery" (queuedDownload)="onQueued($event)" />
    } @else {
    @if (status(); as s) {
      @if (!s.ready) {
        <ui-alert tone="warning" [title]="'Outils de téléchargement absents' | t">
          {{ 'Le serveur ne dispose ni de yt-dlp ni de gallery-dl : un administrateur doit les installer (image Docker construite avec ICC_MEDIA_TOOLS=1).' | t }}
        </ui-alert>
      }
      @if (s.platforms.length === 0) {
        <ui-alert tone="warning">{{ 'Aucune plateforme n’est autorisée sur ce site.' | t }}</ui-alert>
      }

      <ui-card appearance="outlined" class="add">
        <form class="form" (ngSubmit)="submit()">
          <ui-text-field class="url" name="url" type="url" prefixIcon="fa:link" clearable required
                         [label]="'Lien de la publication' | t" [placeholder]="'https://www.instagram.com/p/…'"
                         [hint]="platformsHint()" [(ngModel)]="url" [disabled]="submitting()" />
          <ui-radio-group name="mode" orientation="horizontal" [label]="'À conserver' | t" [(value)]="mode">
            <ui-radio value="media" [description]="'La vidéo avec son, ou les photos de la publication.' | t">{{ 'Vidéo ou photos' | t }}</ui-radio>
            <ui-radio value="audio" [disabled]="!s.audio" [description]="'Piste audio convertie en MP3.' | t">{{ 'Audio seul' | t }}</ui-radio>
          </ui-radio-group>
          <div class="form__actions">
            <button uiButton type="submit" icon="fa:download" [loading]="submitting()" [disabled]="!s.ready || url().trim() === ''">
              {{ 'Télécharger' | t }}
            </button>
            <button uiButton type="button" variant="ghost" (click)="paste()">{{ 'Coller' | t }}</button>
          </div>
        </form>
        <p class="legal">
          {{ 'Ne téléchargez que des contenus que vous avez le droit de conserver (droit d’auteur, droit à l’image, conditions d’utilisation des plateformes). Les fichiers sont effacés après {days} jours.' | t: { days: s.retentionDays } }}
        </p>
      </ui-card>

      @if (s.tools; as tools) {
        <details class="tools">
          <summary>{{ 'Outils du serveur' | t }}</summary>
          <ul>
            @for (tool of toolNames; track tool) {
              <li>
                <code>{{ tool }}</code>
                @if (tools[tool].available) {
                  <ui-badge tone="success" pill>{{ tools[tool].version ?? ('installé' | t) }}</ui-badge>
                } @else {
                  <ui-badge tone="danger" pill>{{ 'absent' | t }}</ui-badge>
                }
              </li>
            }
          </ul>
          <p class="muted small">
            @for (p of s.platforms; track p.id) {
              {{ p.cookies ? ('{platform} : cookies renseignés' | t: { platform: p.label }) : ('{platform} : sans cookies' | t: { platform: p.label }) }}@if (!$last) { · }
            }
          </p>
        </details>
      }
    } @else if (!statusError()) {
      <ui-loader [label]="'Chargement…' | t" />
    }

    @if (manager()) {
      <ui-tabs [ariaLabel]="'Téléchargements' | t" [selectedIndex]="scope() === 'mine' ? 0 : 1" (selectedIndexChange)="switchScope($event === 0 ? 'mine' : 'all')">
        <ui-tab [label]="'Mes téléchargements' | t" icon="fa:user" />
        <ui-tab [label]="'Tous les membres' | t" icon="fa:users" />
      </ui-tabs>
    } @else {
      <h2 class="section">{{ 'Ma bibliothèque' | t }}</h2>
    }

    <ui-tabs class="platforms" [ariaLabel]="'Réseaux sociaux' | t" [selectedIndex]="platformIndex()" (selectedIndexChange)="switchPlatform($event)">
      @for (tab of platformTabs(); track tab.id) {
        <ui-tab [label]="tab.label + ' (' + tab.count + ')'" />
      }
    </ui-tabs>

    @if (accounts().length > 1) {
      <div class="accounts" role="group" [attr.aria-label]="'Comptes' | t">
        <button type="button" class="chip" [class.chip--on]="account() === undefined" [attr.aria-pressed]="account() === undefined"
                (click)="switchAccount(undefined)">{{ 'Tous les comptes' | t }}</button>
        @for (a of accounts(); track a.author) {
          <button type="button" class="chip" [class.chip--on]="account() === a.author" [attr.aria-pressed]="account() === a.author"
                  (click)="switchAccount(a.author)">
            {{ a.author ?? ('Compte inconnu' | t) }} <span class="chip__count">{{ a.count }}</span>
          </button>
        }
      </div>
    }

    <section class="list" [attr.aria-busy]="loading()" aria-live="polite">
      @for (d of items(); track d.id) {
        <dl-download-card [download]="d" [busy]="pending().has(d.id)" (action)="act(d, $event)" (deleteFile)="fileToDelete.set({ download: d, file: $event })" />
      } @empty {
        @if (!loading()) {
          <p class="muted empty">
            @if (platform()) {
              {{ 'Aucun téléchargement {platform} pour l’instant.' | t: { platform: platformLabels[platform() || 'instagram'] } }}
            } @else {
              {{ 'Aucun téléchargement pour l’instant : collez le lien d’une publication ci-dessus.' | t }}
            }
          </p>
        }
      }
    </section>
    @if (loading()) {
      <ui-loader [label]="'Chargement…' | t" />
    } @else if (items().length < total()) {
      <button uiButton variant="outline" class="more" (click)="loadMore()">{{ 'Charger plus' | t }}</button>
    }
    }

    <ui-dialog [open]="fileToDelete() !== null" (closed)="fileToDelete.set(null)" [title]="'Retirer ce média ?' | t" size="sm">
      <p>{{ '« {name} » sera effacé du serveur ; les autres médias de la publication sont conservés.' | t: { name: fileToDelete()?.file?.name ?? '' } }}</p>
      <footer uiDialogFooter>
        <button uiButton variant="ghost" (click)="fileToDelete.set(null)">{{ 'Annuler' | t }}</button>
        <button uiButton variant="danger" icon="fa:trash-can" (click)="confirmDeleteFile()">{{ 'Retirer' | t }}</button>
      </footer>
    </ui-dialog>

    <ui-dialog [open]="toDelete() !== null" (closed)="toDelete.set(null)" [title]="'Supprimer ce téléchargement ?' | t" size="sm">
      <p>{{ 'Les fichiers seront effacés du serveur. Cette action est définitive.' | t }}</p>
      <footer uiDialogFooter>
        <button uiButton variant="ghost" (click)="toDelete.set(null)">{{ 'Annuler' | t }}</button>
        <button uiButton variant="danger" icon="fa:trash-can" (click)="confirmDelete()">{{ 'Supprimer' | t }}</button>
      </footer>
    </ui-dialog>
  `,
  styles: `
    :host { display: flex; flex-direction: column; gap: 1rem; }
    .head { display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; justify-content: space-between; }
    .head h1 { margin: 0; }
    .usage { display: flex; flex-direction: column; gap: .25rem; font-size: .85rem; color: var(--ui-color-text-muted); min-inline-size: 14rem; }
    .usage progress { inline-size: 100%; block-size: .4rem; accent-color: var(--ui-color-primary); }
    .add { inline-size: 100%; }
    .form { display: grid; gap: 1rem; }
    .form__actions { display: flex; flex-wrap: wrap; gap: .5rem; }
    .legal { margin: 1rem 0 0; font-size: .8rem; color: var(--ui-color-text-muted); }
    .tools ul { list-style: none; padding: 0; margin: .5rem 0; display: flex; flex-wrap: wrap; gap: .5rem 1.25rem; }
    .tools li { display: flex; align-items: center; gap: .4rem; }
    .section { margin: .5rem 0 0; font-size: 1.15rem; }
    .platforms { margin-block-end: -.25rem; }
    .accounts { display: flex; flex-wrap: wrap; gap: .4rem; }
    .chip { display: inline-flex; align-items: center; gap: .4rem; padding: .3rem .75rem; border-radius: 999px; cursor: pointer; font: inherit; font-size: .85rem;
            border: 1px solid var(--ui-color-border, #fff3); background: transparent; color: inherit; }
    .chip:hover { border-color: var(--ui-color-primary); }
    .chip:focus-visible { outline: 2px solid var(--ui-color-primary); outline-offset: 2px; }
    .chip--on { border-color: var(--ui-color-primary); background: color-mix(in srgb, var(--ui-color-primary) 18%, transparent); }
    .chip__count { color: var(--ui-color-text-muted); font-size: .75rem; }
    .list { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(min(100%, 24rem), 1fr)); align-items: start; }
    .muted { color: var(--ui-color-text-muted); }
    .small { font-size: .8rem; }
    .empty { grid-column: 1 / -1; }
    .more { align-self: center; }
  `,
})
export class DownloadsPage {
  private readonly api = inject(DownloaderApi);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);

  protected readonly toolNames = ['yt-dlp', 'gallery-dl', 'ffmpeg'] as const;
  protected readonly status = signal<DownloaderStatus | null>(null);
  protected readonly statusError = signal(false);
  protected readonly manager = signal(false);
  /** Bibliothèque ou parcours d'un compte public. */
  protected readonly view = signal<'library' | 'browse'>('library');
  /** Compte à parcourir dès l'ouverture (?view=browse&account=…). */
  protected browseQuery: BrowseQuery | null = null;
  protected readonly scope = signal<Scope>('mine');
  /** Onglet du réseau social affiché ('' : tous). */
  protected readonly platform = signal<PlatformId | ''>('');
  protected readonly counts = signal<Readonly<Record<PlatformId, number>>>({ instagram: 0, facebook: 0, tiktok: 0, youtube: 0 });
  protected readonly platformLabels = PLATFORM_LABELS;
  /** Compte (auteur) affiché : undefined = tous, null = auteur inconnu. */
  protected readonly account = signal<AccountFilter>(undefined);
  protected readonly accounts = signal<DownloadPage['accounts']>([]);
  protected readonly fileToDelete = signal<{ readonly download: MediaDownload; readonly file: MediaFile } | null>(null);
  protected readonly items = signal<readonly MediaDownload[]>([]);
  protected readonly total = signal(0);
  protected readonly page = signal(1);
  protected readonly loading = signal(true);
  protected readonly pending = signal<ReadonlySet<string>>(new Set());
  protected readonly notice = signal<{ readonly tone: 'success' | 'danger' | 'warning'; readonly text: string } | null>(null);
  protected readonly toDelete = signal<MediaDownload | null>(null);
  protected readonly submitting = signal(false);
  protected readonly url = signal('');
  protected readonly mode = signal<Mode>('media');

  protected readonly usagePercent = computed(() => {
    const s = this.status();
    return s && s.quotaBytes > 0 ? Math.min(100, Math.round((s.usedBytes * 100) / s.quotaBytes)) : 0;
  });
  protected readonly platformsHint = computed(() => {
    const names = (this.status()?.platforms ?? []).map((p) => p.label).join(', ');
    return this.t('Publication, reel, short ou vidéo : {platforms}.', { platforms: names });
  });
  /** « Tous » puis les réseaux autorisés ou ayant déjà des téléchargements. */
  protected readonly platformTabs = computed(() => {
    const counts = this.counts();
    const enabled = new Set((this.status()?.platforms ?? []).map((p) => p.id));
    const total = PLATFORM_IDS.reduce((sum, id) => sum + counts[id], 0);
    return [
      { id: '' as const, label: this.t('Tous'), count: total },
      ...PLATFORM_IDS.filter((id) => enabled.has(id) || counts[id] > 0 || id === this.platform())
        .map((id) => ({ id, label: PLATFORM_LABELS[id], count: counts[id] })),
    ];
  });
  protected readonly platformIndex = computed(() => Math.max(0, this.platformTabs().findIndex((tab) => tab.id === this.platform())));
  private readonly hasActive = computed(() => this.items().some((d) => d.status === 'queued' || d.status === 'running'));

  constructor() {
    // Lien d'un widget : ?platform=instagram&account=nom ouvre la bibliothèque filtrée sur ce compte.
    // Avec view=browse (lien d'un autre plugin, ex. fiche de célébrité) : « Parcourir un compte » sur ce compte.
    const query = inject(ActivatedRoute).snapshot.queryParamMap;
    const param = query.get('platform');
    const platform = param && (PLATFORM_IDS as readonly string[]).includes(param) ? (param as PlatformId) : null;
    const account = query.get('account')?.trim().slice(0, 500) ?? '';
    if (query.get('view') === 'browse') {
      this.view.set('browse');
      if (account) {
        this.browseQuery = { account, platform: platform ?? '' };
      }
    } else {
      if (platform) {
        this.platform.set(platform);
      }
      if (account) {
        this.account.set(account.slice(0, 200));
      }
    }
    this.loadStatus();
    this.api.session().subscribe((s) => this.manager.set(new Set(s.user?.permissions ?? []).has(PERMISSIONS.manage)));
    this.load(1);

    // Rafraîchit les téléchargements en attente ou en cours, tant qu'il y en a d'affichés.
    effect((onCleanup) => {
      if (!this.hasActive()) {
        return;
      }
      const timer = setInterval(() => this.refreshActive(), POLL_MS);
      onCleanup(() => clearInterval(timer));
    });
    inject(DestroyRef).onDestroy(() => this.toDelete.set(null));
  }

  protected size(bytes: number): string {
    return formatBytes(bytes, this.i18n.locale());
  }

  protected switchScope(scope: Scope): void {
    if (scope !== this.scope()) {
      this.scope.set(scope);
      this.account.set(undefined);
      this.load(1);
    }
  }

  protected switchPlatform(index: number): void {
    const id = this.platformTabs()[index]?.id ?? '';
    if (id !== this.platform()) {
      this.platform.set(id);
      this.account.set(undefined);
      this.load(1);
    }
  }

  protected switchAccount(account: AccountFilter): void {
    if (account !== this.account()) {
      this.account.set(account);
      this.load(1);
    }
  }

  protected confirmDeleteFile(): void {
    const target = this.fileToDelete();
    this.fileToDelete.set(null);
    if (!target) {
      return;
    }
    this.run(target.download.id, this.api.removeFile(target.download.id, target.file.id), (updated) => {
      this.replace(updated);
      this.loadStatus();
    });
  }

  protected loadMore(): void {
    this.load(this.page() + 1);
  }

  protected async paste(): Promise<void> {
    try {
      const text = (await navigator.clipboard.readText()).trim();
      if (text) {
        this.url.set(text);
      }
    } catch {
      this.notice.set({ tone: 'warning', text: this.t('Le navigateur refuse l’accès au presse-papiers : collez le lien avec Ctrl+V.') });
    }
  }

  protected submit(): void {
    const url = this.url().trim();
    if (!url || this.submitting()) {
      return;
    }
    this.submitting.set(true);
    this.api.create(url, this.mode()).subscribe({
      next: (download) => {
        this.submitting.set(false);
        this.url.set('');
        this.notice.set(null);
        this.added(download);
      },
      error: (e: unknown) => {
        this.submitting.set(false);
        this.fail(e);
      },
    });
  }

  /** Publication ajoutée depuis « Parcourir un compte » : visible dans la bibliothèque au retour. */
  protected onQueued(download: MediaDownload): void {
    this.added(download);
  }

  /** Nouveau téléchargement du membre : compté dans son onglet, affiché si l'onglet courant le montre. */
  private added(download: MediaDownload): void {
    this.counts.update((c) => ({ ...c, [download.platform]: c[download.platform] + 1 }));
    // Le compte n'est connu qu'à la fin du téléchargement : affiché seulement sans filtre de compte.
    if ((this.platform() === '' || this.platform() === download.platform) && this.account() === undefined) {
      this.items.update((list) => [download, ...list.filter((d) => d.id !== download.id)]);
      this.total.update((n) => n + 1);
    }
  }

  protected act(download: MediaDownload, action: CardAction): void {
    if (action === 'delete') {
      this.toDelete.set(download);
      return;
    }
    this.run(download.id, action === 'cancel' ? this.api.cancel(download.id) : this.api.retry(download.id), (updated) => this.replace(updated));
  }

  protected confirmDelete(): void {
    const download = this.toDelete();
    this.toDelete.set(null);
    if (!download) {
      return;
    }
    this.run(download.id, this.api.remove(download.id), () => {
      this.items.update((list) => list.filter((d) => d.id !== download.id));
      this.total.update((n) => Math.max(0, n - 1));
      this.counts.update((c) => ({ ...c, [download.platform]: Math.max(0, c[download.platform] - 1) }));
      if (download.status === 'done') {
        this.accounts.update((list) => list.map((a) => (a.author === download.author ? { ...a, count: a.count - 1 } : a)).filter((a) => a.count > 0));
      }
      this.loadStatus();
    });
  }

  private run<T>(id: string, request: Observable<T>, done: (value: T) => void): void {
    this.pending.update((s) => new Set(s).add(id));
    const release = (): void => this.pending.update((s) => { const next = new Set(s); next.delete(id); return next; });
    request.subscribe({
      next: (value) => { release(); done(value); },
      error: (e: unknown) => { release(); this.fail(e); },
    });
  }

  private load(page: number): void {
    this.loading.set(true);
    this.api.list(this.scope(), this.platform(), this.account(), page, PAGE_SIZE).subscribe({
      next: (result) => {
        this.items.update((list) => (page === 1 ? result.items : [...list, ...result.items.filter((d) => !list.some((x) => x.id === d.id))]));
        this.total.set(result.total);
        this.counts.set(result.counts);
        this.accounts.set(result.accounts);
        this.page.set(page);
        this.loading.set(false);
      },
      error: (e: unknown) => {
        this.loading.set(false);
        this.fail(e);
      },
    });
  }

  /** Comptes à jour après la fin d'un téléchargement (son auteur n'était pas encore connu). */
  private refreshAccounts(): void {
    this.api.list(this.scope(), this.platform(), undefined, 1, 1).subscribe({
      next: (result) => { this.accounts.set(result.accounts); this.counts.set(result.counts); },
      error: () => undefined,
    });
  }

  private loadStatus(): void {
    this.api.status().subscribe({
      next: (s) => { this.status.set(s); this.statusError.set(false); },
      error: (e: unknown) => { this.statusError.set(true); this.fail(e); },
    });
  }

  private refreshActive(): void {
    for (const d of this.items().filter((x) => x.status === 'queued' || x.status === 'running')) {
      this.api.get(d.id).subscribe({
        next: (updated) => {
          this.replace(updated);
          if (updated.status === 'done') {
            this.loadStatus();
            this.refreshAccounts();
          }
        },
        error: () => this.items.update((list) => list.filter((x) => x.id !== d.id)),
      });
    }
  }

  private replace(updated: MediaDownload): void {
    this.items.update((list) => list.map((d) => (d.id === updated.id ? updated : d)));
  }

  private fail(error: unknown): void {
    const message = error instanceof HttpErrorResponse && typeof error.error?.error === 'string'
      ? (error.error.error as string)
      : this.t('Une erreur est survenue. Réessayez plus tard.');
    this.notice.set({ tone: 'danger', text: message });
  }
}
