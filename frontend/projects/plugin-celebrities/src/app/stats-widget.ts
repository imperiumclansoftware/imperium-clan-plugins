import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, ElementRef, computed, effect, inject, signal, viewChild } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { UiChart, UiChartData, UiChartType, UiSelect, UiSelectOption, UiWidgetBack, UiWidgetFront, UiWidgetSettings, injectUiWidgetContext } from 'ic-angular-uikit';
import { I18n, TranslatePipe, i18nKey, provideI18nDomain } from 'icc-sdk';
import { DEPARTMENTS, DOMAIN, GENDERS, IMAGE_SOURCES } from './api';

/** Statistiques proposées (codes de GET /celebrities/widget/stats/{stat}). */
export type StatCode =
  | 'ages' | 'genders' | 'nationalities' | 'heights' | 'decades' | 'months'
  | 'occupations' | 'departments' | 'net-worth' | 'credits' | 'gallery' | 'completeness';

interface StatsWidgetConfig {
  stat: StatCode;
}

/** Réponse du serveur : catégories brutes (codes ou textes) et séries alignées. */
interface StatResponse {
  readonly labels: readonly string[];
  readonly series: readonly { readonly key: string; readonly values: readonly number[] }[];
  readonly total: number;
}

interface StatDef {
  readonly title: string;
  readonly type: UiChartType;
  readonly horizontal?: boolean;
  readonly stacked?: boolean;
  /** Catégories gardées (classements). */
  readonly top?: number;
  /** Légende de l'axe des catégories (tableau au verso). */
  readonly category: string;
}

const STATS: Readonly<Record<StatCode, StatDef>> = {
  ages: { title: i18nKey('Pyramide des âges'), type: 'bar', horizontal: true, stacked: true, category: i18nKey('Âge') },
  genders: { title: i18nKey('Répartition par genre'), type: 'donut', category: i18nKey('Genre') },
  nationalities: { title: i18nKey('Nationalités'), type: 'bar', horizontal: true, top: 10, category: i18nKey('Nationalité') },
  heights: { title: i18nKey('Tailles'), type: 'bar', stacked: true, category: i18nKey('Taille (cm)') },
  decades: { title: i18nKey('Décennies de naissance'), type: 'bar', category: i18nKey('Décennie') },
  months: { title: i18nKey('Mois de naissance'), type: 'bar', category: i18nKey('Mois') },
  occupations: { title: i18nKey('Métiers'), type: 'bar', horizontal: true, top: 10, category: i18nKey('Métier') },
  departments: { title: i18nKey('Spécialités'), type: 'donut', category: i18nKey('Spécialité') },
  'net-worth': { title: i18nKey('Plus grandes fortunes'), type: 'bar', horizontal: true, category: i18nKey('Célébrité') },
  credits: { title: i18nKey('Filmographies les plus longues'), type: 'bar', horizontal: true, category: i18nKey('Célébrité') },
  gallery: { title: i18nKey('Images de la galerie par source'), type: 'donut', category: i18nKey('Source') },
  completeness: { title: i18nKey('Fiches complètes'), type: 'bar', horizontal: true, category: i18nKey('Information') },
};

const SERIES: Readonly<Record<string, string>> = {
  female: i18nKey('Femmes'),
  male: i18nKey('Hommes'),
  other: i18nKey('Autres ou non renseigné'),
  count: i18nKey('Fiches'),
  usd: i18nKey('Fortune'),
  percent: i18nKey('Fiches renseignées'),
};

const FIELDS: Readonly<Record<string, string>> = {
  portrait: i18nKey('Portrait'),
  biography: i18nKey('Biographie'),
  birthDate: i18nKey('Date de naissance'),
  gender: i18nKey('Genre'),
  nationalities: i18nKey('Nationalité'),
  heightCm: i18nKey('Taille'),
  occupations: i18nKey('Métiers'),
  socials: i18nKey('Réseaux sociaux'),
  netWorthUsd: i18nKey('Fortune'),
};

/** Place réservée sous le graphique à sa légende (séries multiples, secteurs). */
const LEGEND_SPACE = 36;

/**
 * Widget « Statistiques des célébrités » : un graphique au choix pour chaque widget (pyramide des âges, nationalités,
 * tailles, naissances, métiers, fortunes…) ; au verso, les mêmes valeurs en tableau.
 */
@Component({
  selector: 'celeb-stats-widget',
  imports: [TranslatePipe, UiChart, UiSelect, UiWidgetBack, UiWidgetFront, UiWidgetSettings],
  providers: [provideI18nDomain(DOMAIN)],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        <p class="caption">{{ caption() }}</p>
        <div class="plot" #plot>
          @if (data.error()) {
            <p class="muted">{{ 'Les statistiques sont indisponibles pour le moment.' | t }}</p>
          } @else if (chart(); as c) {
            @if (c.labels.length === 0) {
              <p class="muted">{{ 'Pas encore de données pour cette statistique.' | t }}</p>
            } @else {
              <ui-chart [type]="def().type" [data]="c" [horizontal]="def().horizontal ?? false" [stacked]="def().stacked ?? false"
                        [height]="height()" [format]="format()" [label]="title()" [categoryLabel]="def().category | t"
                        [maxSlices]="7" [otherLabel]="'Autres' | t" [centerLabel]="centerLabel()" />
            }
          } @else {
            <p class="muted">{{ 'Chargement…' | t }}</p>
          }
        </div>
      </div>
    </ng-template>

    <ng-template uiWidgetBack>
      @if (chart(); as c) {
        <table class="table">
          <caption>{{ title() }}</caption>
          <thead>
            <tr>
              <th scope="col">{{ def().category | t }}</th>
              @for (s of c.series; track s.name) { <th scope="col">{{ s.name }}</th> }
            </tr>
          </thead>
          <tbody>
            @for (label of c.labels; track $index; let i = $index) {
              <tr>
                <th scope="row">{{ label }}</th>
                @for (s of c.series; track s.name) { <td>{{ format()(s.values[i] ?? 0) }}</td> }
              </tr>
            }
          </tbody>
        </table>
      }
    </ng-template>

    <ng-template uiWidgetSettings>
      <ui-select [label]="'Statistique' | t" [options]="statOptions()" [value]="stat()" (valueChange)="ctx.updateConfig({ stat: $event ?? 'ages' })" />
    </ng-template>
  `,
  styles: `
    /* Calé sur la face du widget (positionnée, hauteur imposée par le tableau de bord) : le contenu de la face est dans
       un bloc de hauteur automatique, une hauteur en % ne limiterait rien. */
    .widget { position: absolute; inset: var(--ui-flip-card-padding, 1rem); display: grid; grid-template-rows: auto minmax(0, 1fr); gap: .25rem; }
    .caption { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    /* Le graphique est retiré du flux : sa hauteur ne peut pas agrandir la zone mesurée (sinon boucle sans fin). */
    .plot { position: relative; min-block-size: 0; overflow: hidden; }
    .plot > ui-chart, .plot > .muted { position: absolute; inset: 0; }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
    .table { inline-size: 100%; border-collapse: collapse; font-size: .85rem; }
    .table caption { margin-block-end: .5rem; text-align: start; font-weight: 600; }
    .table th, .table td { padding: .25rem .5rem; border-block-end: 1px solid var(--ui-color-border); text-align: start; }
    .table td { text-align: end; font-variant-numeric: tabular-nums; }
  `,
})
export class StatsWidget {
  protected readonly ctx = injectUiWidgetContext<StatsWidgetConfig>();
  private readonly http = inject(HttpClient);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);
  private readonly plot = viewChild<ElementRef<HTMLElement>>('plot');
  private readonly available = signal(240);

  protected readonly stat = computed<StatCode>(() => {
    const stat = this.ctx.config().stat;
    return stat in STATS ? stat : 'ages';
  });
  protected readonly def = computed(() => STATS[this.stat()]);
  protected readonly title = computed(() => this.t(this.def().title));
  protected readonly statOptions = computed<UiSelectOption<StatCode>[]>(() =>
    (Object.keys(STATS) as StatCode[]).map((s) => ({ value: s, label: this.t(STATS[s].title) })),
  );

  protected readonly data = rxResource({
    params: () => ({ stat: this.stat() }),
    stream: ({ params }) => this.http.get<StatResponse>(`/api/ext/imperium.celebrities/celebrities/widget/stats/${params.stat}`),
  });

  protected readonly caption = computed(() => {
    const total = this.data.value()?.total;
    return total === undefined ? this.title() : `${this.title()} · ${this.t('{count} fiche(s)', { count: total })}`;
  });

  /** Données du graphique : libellés traduits, hommes à gauche de la pyramide (valeurs négatives). */
  protected readonly chart = computed<UiChartData | null>(() => {
    const r = this.data.value();
    if (!r) return null;
    const stat = this.stat();
    const keep = this.def().top ?? r.labels.length;
    return {
      labels: r.labels.slice(0, keep).map((l) => this.label(stat, l)),
      series: r.series.map((s) => ({
        name: this.t(SERIES[s.key] ?? s.key),
        values: s.values.slice(0, keep).map((v) => (stat === 'ages' && s.key === 'male' ? -v : v)),
      })),
    };
  });

  protected readonly height = computed(() => {
    const c = this.chart();
    const legend = c && (this.def().type === 'donut' || c.series.length > 1) ? LEGEND_SPACE : 0;
    return Math.max(120, this.available() - legend);
  });

  protected readonly centerLabel = computed(() => (this.def().type === 'donut' ? this.t('Total') : ''));

  protected readonly format = computed<(value: number) => string>(() => {
    const locale = this.i18n.locale();
    switch (this.stat()) {
      case 'net-worth': {
        const money = new Intl.NumberFormat(locale, { style: 'currency', currency: 'USD', notation: 'compact', maximumFractionDigits: 1 });
        return (v) => money.format(v);
      }
      case 'completeness': {
        const percent = new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 0 });
        return (v) => percent.format(v / 100);
      }
      default: {
        const number = new Intl.NumberFormat(locale, { maximumFractionDigits: 1 });
        return (v) => number.format(Math.abs(v));
      }
    }
  });

  constructor() {
    // Le graphique prend la hauteur laissée par le widget (ui-chart attend une hauteur en pixels).
    const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(([entry]) => {
      const h = Math.floor(entry?.contentRect.height ?? 0);
      if (h > 0 && h !== this.available()) this.available.set(h);
    });
    effect((onCleanup) => {
      const el = this.plot()?.nativeElement;
      if (!el || !observer) return;
      observer.observe(el);
      onCleanup(() => observer.unobserve(el));
    });
    inject(DestroyRef).onDestroy(() => observer?.disconnect());
  }

  private label(stat: StatCode, raw: string): string {
    switch (stat) {
      case 'genders':
        return raw in GENDERS ? this.t(GENDERS[raw as keyof typeof GENDERS]) : this.t('Non renseigné');
      case 'departments':
        return DEPARTMENTS[raw] ? this.t(DEPARTMENTS[raw]) : raw;
      case 'gallery':
        return raw in IMAGE_SOURCES ? this.t(IMAGE_SOURCES[raw as keyof typeof IMAGE_SOURCES]) : raw;
      case 'completeness':
        return FIELDS[raw] ? this.t(FIELDS[raw]) : raw;
      case 'months':
        return new Intl.DateTimeFormat(this.i18n.locale(), { month: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2000, Number(raw) - 1, 1)));
      case 'decades':
        return this.t('Années {decade}', { decade: raw });
      default:
        return raw;
    }
  }
}
