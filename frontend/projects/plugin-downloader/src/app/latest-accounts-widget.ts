import { ChangeDetectionStrategy, Component, ElementRef, computed, effect, inject, signal, viewChild } from '@angular/core';
import { rxResource, toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { UiIcon, UiSelect, UiSelectOption, UiSwitch, UiWidgetFront, UiWidgetSettings, injectUiWidgetContext, fontAwesomeSvg, provideUiIcons } from 'ic-angular-uikit';
import { faChevronLeft, faChevronRight } from '@fortawesome/free-solid-svg-icons';
import { I18n, TranslatePipe, provideI18nDomain } from 'icc-sdk';
import { catchError, map, of } from 'rxjs';
import { DOMAIN, DownloaderApi, LatestAccount, PERMISSIONS, PLATFORM_IDS, PLATFORM_LABELS, PlatformId, fileUrl } from './api';

/** Réglages d'une instance du widget, enregistrés avec la disposition du tableau de bord. */
interface LatestAccountsConfig {
  platform: PlatformId | '';
  scope: 'mine' | 'all';
  autoplay: boolean;
}

/** Délai entre deux comptes en défilement automatique. */
const AUTOPLAY_MS = 6000;

/** Vignette d'un compte : image (ou vidéo, première image) de son dernier téléchargement. */
interface Tile {
  readonly account: LatestAccount;
  readonly src: string | null;
  readonly video: boolean;
}

/**
 * Widget « Derniers comptes téléchargés » : carrousel d'une image par compte (les dix comptes les plus récemment
 * téléchargés d'un réseau, au choix par instance), tirée de son dernier téléchargement ; chaque image mène à la
 * bibliothèque filtrée sur ce compte. Glissé (défilement à aimantation), flèches, points et défilement automatique
 * (suspendu au survol, au focus, et désactivé si le système demande moins d'animations).
 */
@Component({
  selector: 'dl-latest-accounts-widget',
  imports: [FormsModule, RouterLink, TranslatePipe, UiIcon, UiSelect, UiSwitch, UiWidgetFront, UiWidgetSettings],
  // Icônes propres au plugin (jeu « dl ») : le widget s'affiche hors des routes du plugin.
  providers: [provideI18nDomain(DOMAIN), provideUiIcons([fontAwesomeSvg([faChevronLeft, faChevronRight], 'dl')])],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        <p class="caption">{{ caption() }}</p>
        @if (latest.error()) {
          <p class="muted">{{ 'Les derniers téléchargements sont indisponibles pour le moment.' | t }}</p>
        } @else if (tiles(); as list) {
          @if (list.length === 0) {
            <p class="muted">{{ 'Aucun téléchargement terminé pour le moment.' | t }}</p>
          } @else {
            <section class="carousel" [attr.aria-label]="'Derniers comptes téléchargés' | t" aria-roledescription="carousel"
                     (mouseenter)="hovered.set(true)" (mouseleave)="hovered.set(false)"
                     (focusin)="focused.set(true)" (focusout)="focused.set(false)">
              <ul #track class="track" (scroll)="onScroll(track)">
                @for (tile of list; track tile.account.author; let i = $index) {
                  <li class="slide" aria-roledescription="slide"
                      [attr.aria-label]="'{index} sur {total}' | t: { index: i + 1, total: list.length }"
                      [attr.aria-hidden]="i !== current() ? 'true' : null" [attr.inert]="i !== current() ? '' : null">
                    <a [routerLink]="libraryLink" [queryParams]="{ platform: tile.account.download.platform, account: tile.account.author }">
                      @if (tile.src && tile.video) {
                        <video class="media" [src]="tile.src + '#t=0.5'" muted playsinline preload="metadata" aria-hidden="true"></video>
                      } @else if (tile.src) {
                        <img class="backdrop" [src]="tile.src" alt="" aria-hidden="true" loading="lazy" />
                        <img class="media" [src]="tile.src" alt="" loading="lazy" decoding="async" />
                      } @else {
                        <span class="nomedia" aria-hidden="true"><ui-icon name="fa:music" /></span>
                      }
                      <span class="label">
                        <span class="name">{{ tile.account.author }}</span>
                        <span class="meta">
                          {{ tile.account.count === 1 ? ('1 publication téléchargée' | t) : ('{count} publications téléchargées' | t: { count: tile.account.count }) }}
                          @if (tile.account.download.title; as title) { · {{ title }} }
                        </span>
                      </span>
                    </a>
                  </li>
                }
              </ul>
              @if (list.length > 1) {
                <button type="button" class="nav nav--prev" [attr.aria-label]="'Compte précédent' | t" (click)="go(track, current() - 1)">
                  <ui-icon name="dl:chevron-left" />
                </button>
                <button type="button" class="nav nav--next" [attr.aria-label]="'Compte suivant' | t" (click)="go(track, current() + 1)">
                  <ui-icon name="dl:chevron-right" />
                </button>
                <div class="dots">
                  @for (tile of list; track tile.account.author; let i = $index) {
                    <button type="button" class="dot" [class.dot--on]="i === current()" [attr.aria-current]="i === current() ? 'true' : null"
                            [attr.aria-label]="tile.account.author" (click)="go(track, i)"></button>
                  }
                </div>
              }
            </section>
          }
        } @else {
          <p class="muted">{{ 'Chargement…' | t }}</p>
        }
      </div>
    </ng-template>

    <ng-template uiWidgetSettings>
      <div class="settings">
        <ui-select [label]="'Réseau social' | t" [options]="platformOptions()" [ngModel]="platform()" (ngModelChange)="ctx.updateConfig({ platform: $event })" />
        <ui-switch [ngModel]="autoplay()" (ngModelChange)="ctx.updateConfig({ autoplay: $event })">{{ 'Défilement automatique' | t }}</ui-switch>
        @if (manager()) {
          <ui-select [label]="'Téléchargements' | t" [options]="scopeOptions()" [ngModel]="scope()" (ngModelChange)="ctx.updateConfig({ scope: $event })" />
        }
      </div>
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: auto 1fr; gap: .5rem; block-size: 100%; min-block-size: 0; }
    .caption { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
    .carousel { position: relative; min-block-size: 0; border-radius: .5rem; overflow: hidden; background: #000; }
    .track { list-style: none; margin: 0; padding: 0; block-size: 100%; display: grid; grid-auto-flow: column; grid-auto-columns: 100%;
      overflow-x: auto; overscroll-behavior-inline: contain; scroll-snap-type: x mandatory; scrollbar-width: none; }
    .track::-webkit-scrollbar { display: none; }
    .slide { position: relative; scroll-snap-align: start; scroll-snap-stop: always; min-block-size: 0; }
    .slide a { position: absolute; inset: 0; display: block; color: #fff; text-decoration: none; overflow: hidden; }
    .slide a:focus-visible { outline: 2px solid var(--ui-color-primary, #fff); outline-offset: -4px; }
    .backdrop { position: absolute; inset: -10%; inline-size: 120%; block-size: 120%; object-fit: cover; filter: blur(24px) brightness(.55); }
    .media { position: absolute; inset: 0; inline-size: 100%; block-size: 100%; object-fit: contain; }
    video.media { object-fit: cover; }
    .nomedia { position: absolute; inset: 0; display: grid; place-items: center; font-size: 3rem; color: var(--ui-color-text-muted); }
    .label { position: absolute; inset: auto 0 0; display: grid; gap: .1rem; padding: 2.5rem 1rem 1.9rem; background: linear-gradient(transparent, rgb(0 0 0 / .8)); }
    .name { font-weight: 700; font-size: 1.05rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .meta { font-size: .8rem; opacity: .85; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .slide a:hover .name { text-decoration: underline; }
    .nav { position: absolute; inset-block-start: 50%; translate: 0 -50%; display: grid; place-items: center; inline-size: 2.25rem; block-size: 2.25rem;
      border: 0; border-radius: 999px; background: rgb(0 0 0 / .45); color: #fff; font-size: 1.25rem; cursor: pointer; opacity: .8; transition: opacity .15s, background .15s; }
    .nav:hover, .nav:focus-visible { opacity: 1; background: rgb(0 0 0 / .7); }
    .nav--prev { inset-inline-start: .5rem; }
    .nav--next { inset-inline-end: .5rem; }
    .dots { position: absolute; inset: auto 0 .6rem; display: flex; justify-content: center; gap: .1rem; }
    .dot { inline-size: 1.25rem; block-size: 1.25rem; padding: 0; border: 0; background: none; cursor: pointer; display: grid; place-items: center; }
    .dot::before { content: ''; inline-size: .45rem; block-size: .45rem; border-radius: 999px; background: rgb(255 255 255 / .45); transition: inline-size .2s, background .2s; }
    .dot--on::before { inline-size: 1.1rem; background: #fff; }
    .settings { display: grid; gap: 1rem; }
    @media (prefers-reduced-motion: no-preference) { .track { scroll-behavior: smooth; } }
  `,
})
export class LatestAccountsWidget {
  protected readonly ctx = injectUiWidgetContext<LatestAccountsConfig>();
  private readonly api = inject(DownloaderApi);
  private readonly t = inject(I18n).scope(DOMAIN);

  /** Bibliothèque du plugin (/p/imperium.downloader), filtrée par les paramètres de la vignette. */
  protected readonly libraryLink = ['/p', DOMAIN];

  protected readonly manager = toSignal(
    this.api.session().pipe(
      map((s) => (s.user?.permissions ?? []).includes(PERMISSIONS.manage)),
      catchError(() => of(false)),
    ),
    { initialValue: false },
  );
  /** Réglages effectifs : tous les réseaux, mes téléchargements, tant que rien n'est choisi. */
  protected readonly platform = computed<PlatformId | ''>(() => {
    const value = this.ctx.config().platform;
    return value && PLATFORM_IDS.includes(value) ? value : '';
  });
  protected readonly autoplay = computed(() => this.ctx.config().autoplay ?? true);
  protected readonly scope = computed<'mine' | 'all'>(() => (this.ctx.config().scope === 'all' && this.manager() ? 'all' : 'mine'));

  protected readonly latest = rxResource({
    params: () => ({ scope: this.scope(), platform: this.platform() }),
    stream: ({ params }) => this.api.latestAccounts(params.scope, params.platform),
  });

  protected readonly tiles = computed<readonly Tile[] | undefined>(() =>
    this.latest.value()?.accounts.map((account) => {
      const files = account.download.files;
      const file = files.find((f) => f.kind === 'image') ?? files.find((f) => f.kind === 'video');
      return { account, src: file ? fileUrl(file, true) : null, video: file?.kind === 'video' };
    }),
  );

  /** Compte affiché (index de la diapositive visible). */
  protected readonly current = signal(0);
  protected readonly hovered = signal(false);
  protected readonly focused = signal(false);
  /** Piste du carrousel (dans le gabarit du recto, rendu par le tableau de bord). */
  private readonly track = viewChild<ElementRef<HTMLElement>>('track');

  constructor() {
    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;
    effect((onCleanup) => {
      const count = this.tiles()?.length ?? 0;
      if (!this.autoplay() || reducedMotion || count < 2 || this.hovered() || this.focused() || this.ctx.editing() || this.ctx.flipped()) {
        return;
      }
      const timer = setInterval(() => {
        const track = this.track()?.nativeElement;
        if (track && document.visibilityState === 'visible') {
          this.go(track, this.current() + 1);
        }
      }, AUTOPLAY_MS);
      onCleanup(() => clearInterval(timer));
    });
  }

  protected onScroll(track: HTMLElement): void {
    const index = Math.round(Math.abs(track.scrollLeft) / Math.max(1, track.clientWidth));
    if (index !== this.current()) {
      this.current.set(index);
    }
  }

  /** Va au compte voulu (en boucle aux extrémités). */
  protected go(track: HTMLElement, index: number): void {
    const count = track.children.length;
    if (count === 0) {
      return;
    }
    const target = ((index % count) + count) % count;
    const rtl = getComputedStyle(track).direction === 'rtl';
    track.scrollTo({ left: (rtl ? -1 : 1) * target * track.clientWidth });
    this.current.set(target);
  }

  protected readonly caption = computed(() => {
    const network = this.platform();
    const label = network ? PLATFORM_LABELS[network] : this.t('Tous les réseaux');
    return this.scope() === 'all'
      ? this.t('{network} · derniers comptes téléchargés par les membres', { network: label })
      : this.t('{network} · vos derniers comptes téléchargés', { network: label });
  });
  protected readonly platformOptions = computed<UiSelectOption<string>[]>(() => [
    { value: '', label: this.t('Tous les réseaux') },
    ...PLATFORM_IDS.map((id) => ({ value: id, label: PLATFORM_LABELS[id] })),
  ]);
  protected readonly scopeOptions = computed<UiSelectOption<string>[]>(() => [
    { value: 'mine', label: this.t('Les miens') },
    { value: 'all', label: this.t('Ceux de tous les membres') },
  ]);
}
