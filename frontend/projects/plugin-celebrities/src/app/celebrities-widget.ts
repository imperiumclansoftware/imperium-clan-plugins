import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { UiCarousel, UiCarouselSlide, UiSelect, UiSelectOption, UiSwitch, UiWidgetFront, UiWidgetSettings, injectUiWidgetContext } from 'ic-angular-uikit';
import { I18n, TranslatePipe, i18nKey, provideI18nDomain } from 'icc-sdk';
import { map } from 'rxjs';
import { DOMAIN, SheetSummary } from './api';
import { assetUrl } from './asset';

/** Réglages d'une instance du widget, enregistrés avec la disposition du tableau de bord. */
interface CelebritiesWidgetConfig {
  mode: 'recent' | 'birthdays';
  autoplay: boolean;
}

interface WidgetItem extends SheetSummary {
  readonly birthday?: { readonly date: string; readonly age: number; readonly days: number };
}

const MODES: Record<CelebritiesWidgetConfig['mode'], string> = {
  recent: i18nKey('Dernières fiches'),
  birthdays: i18nKey('Prochains anniversaires'),
};

/**
 * Widget « Célébrités » : carrousel de portraits — dernières fiches créées ou prochains anniversaires (au choix pour
 * chaque widget) ; chaque portrait ouvre la fiche.
 */
@Component({
  selector: 'celeb-celebrities-widget',
  imports: [FormsModule, RouterLink, TranslatePipe, UiCarousel, UiCarouselSlide, UiSelect, UiSwitch, UiWidgetFront, UiWidgetSettings],
  providers: [provideI18nDomain(DOMAIN)],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        <p class="caption">{{ caption() }}</p>
        @if (items.error()) {
          <p class="muted">{{ 'Les fiches sont indisponibles pour le moment.' | t }}</p>
        } @else if (items.value(); as list) {
          @if (list.length === 0) {
            <p class="muted">
              @if (mode() === 'birthdays') { {{ 'Aucune date de naissance connue.' | t }} } @else { {{ 'Aucune fiche pour le moment.' | t }} }
            </p>
          } @else {
            <ui-carousel class="carousel" [ariaLabel]="caption()" [slidesPerView]="20" [autoplay]="autoplay() ? 6000 : 0"
                         [previousLabel]="'Précédent' | t" [nextLabel]="'Suivant' | t" [pauseLabel]="'Pause' | t" [playLabel]="'Lecture' | t">
              @for (item of list; track item.id) {
                <ui-carousel-slide [label]="item.name">
                  <a class="card" [routerLink]="item.url">
                    @if (asset(item.portraitUrl); as src) {
                      <img [src]="src" alt="" loading="lazy" decoding="async" />
                    } @else {
                      <span class="noimage" aria-hidden="true">{{ initials(item.name) }}</span>
                    }
                    <span class="name">{{ item.name }}</span>
                    @if (item.birthday; as b) {
                      <span class="meta" [class.today]="b.days === 0">
                        @if (b.days === 0) { {{ 'Aujourd’hui' | t }} } @else { {{ dayMonth(b.date) }} } · {{ '{age} ans' | t: { age: b.age } }}
                      </span>
                    } @else if (item.occupations.length) {
                      <span class="meta">{{ item.occupations[0] }}</span>
                    }
                  </a>
                </ui-carousel-slide>
              }
            </ui-carousel>
          }
        } @else {
          <p class="muted">{{ 'Chargement…' | t }}</p>
        }
      </div>
    </ng-template>

    <ng-template uiWidgetSettings>
      <div class="settings">
        <ui-select [label]="'Afficher' | t" [options]="modeOptions()" [ngModel]="mode()" (ngModelChange)="ctx.updateConfig({ mode: $event })" />
        <ui-switch [ngModel]="autoplay()" (ngModelChange)="ctx.updateConfig({ autoplay: $event })">{{ 'Défilement automatique' | t }}</ui-switch>
      </div>
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: auto 1fr; gap: .5rem; block-size: 100%; min-block-size: 0; }
    .caption { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
    .carousel { --ui-carousel-min-slide: 7.5rem; --ui-carousel-gap: .75rem; min-block-size: 0; }
    .card { display: grid; gap: .2rem; color: inherit; text-decoration: none; }
    .card:hover .name, .card:focus-visible .name { text-decoration: underline; }
    .card img, .noimage { inline-size: 100%; aspect-ratio: 2 / 3; object-fit: cover; object-position: top; border-radius: .4rem; background: var(--ui-color-surface-muted, #222); }
    .noimage { display: grid; place-items: center; font-size: 1.6rem; font-weight: 600; color: var(--ui-color-text-muted); }
    .name { font-size: .85rem; font-weight: 600; line-height: 1.2; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .meta { font-size: .75rem; color: var(--ui-color-text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .today { color: var(--ui-color-primary); font-weight: 600; }
    .settings { display: grid; gap: 1rem; }
  `,
})
export class CelebritiesWidget {
  protected readonly ctx = injectUiWidgetContext<CelebritiesWidgetConfig>();
  private readonly http = inject(HttpClient);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);

  protected readonly mode = computed<CelebritiesWidgetConfig['mode']>(() => (this.ctx.config().mode === 'birthdays' ? 'birthdays' : 'recent'));
  protected readonly autoplay = computed(() => this.ctx.config().autoplay ?? false);
  protected readonly caption = computed(() => this.t(MODES[this.mode()]));
  protected readonly modeOptions = computed<UiSelectOption<string>[]>(() =>
    (Object.keys(MODES) as CelebritiesWidgetConfig['mode'][]).map((m) => ({ value: m, label: this.t(MODES[m]) })),
  );

  protected readonly items = rxResource({
    params: () => ({ mode: this.mode() }),
    stream: ({ params }) =>
      this.http.get<{ items: WidgetItem[] }>('/api/ext/imperium.celebrities/celebrities/widget', { params }).pipe(map((r) => r.items)),
  });

  protected asset(url: string | null): string | null {
    return assetUrl(url);
  }

  protected initials(name: string): string {
    return name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]?.toUpperCase() ?? '').join('');
  }

  /** « 3 janv. » (date du serveur, sans fuseau). */
  protected dayMonth(date: string): string {
    return new Intl.DateTimeFormat(this.i18n.locale(), { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`));
  }
}
