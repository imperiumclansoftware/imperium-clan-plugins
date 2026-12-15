import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { UiButton, UiSelect, UiSelectOption, UiTextField, UiWidgetBack, UiWidgetFront, UiWidgetSettings, injectUiWidgetContext, fontAwesomeSvg, provideUiIcons } from 'ic-angular-uikit';
import { I18n, TranslatePipe, provideI18nDomain } from 'icc-sdk';
import { faRightLeft } from '@fortawesome/free-solid-svg-icons';
import { Observable, catchError, forkJoin, map, of } from 'rxjs';
import { Conversion, DOMAIN, ExchangeRate, NinjasApi, errorMessage } from './api';
import { Attribution } from './attribution';

interface ExchangeConfig {
  base: string;
  targets: string;
}

/** Devises proposées (codes ISO 4217 courants). */
const CURRENCIES = ['EUR', 'USD', 'GBP', 'CHF', 'JPY', 'CAD', 'AUD', 'NZD', 'CNY', 'HKD', 'SGD', 'SEK', 'NOK', 'DKK', 'PLN', 'CZK', 'HUF', 'RON',
  'TRY', 'INR', 'BRL', 'MXN', 'ZAR', 'KRW', 'MAD', 'TND', 'XOF', 'AED', 'SAR', 'ILS'] as const;
/** Chaque devise affichée coûte un appel : quatre au plus. */
const MAX_TARGETS = 4;
const DEFAULT_TARGETS = 'USD, GBP, CHF';

interface Row {
  readonly code: string;
  readonly rate: ExchangeRate | null;
}

/**
 * Widget « Taux de change » : cours quotidiens (offre gratuite) d'une devise vers quatre autres au plus (recto),
 * convertisseur (verso). Devises choisies dans les réglages de chaque widget.
 */
@Component({
  selector: 'nj-exchange-widget',
  imports: [Attribution, FormsModule, TranslatePipe, UiButton, UiSelect, UiTextField, UiWidgetBack, UiWidgetFront, UiWidgetSettings],
  providers: [provideI18nDomain(DOMAIN), provideUiIcons([fontAwesomeSvg([faRightLeft], 'nj')])],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        @if (status.value(); as s) {
          @if (!s.configured) {
            <p class="muted">{{ 'Le service API Ninjas n’est pas encore configuré : un administrateur doit renseigner la clé d’API (Administration › Plugins › API Ninjas › Réglages).' | t }}</p>
          } @else if (rates.error()) {
            <p class="muted">{{ error(rates.error()) }}</p>
          } @else if (rates.value(); as rows) {
            <table>
              <caption>{{ 'Pour 1 {base}' | t: { base: base() } }}</caption>
              <tbody>
                @for (row of rows; track row.code) {
                  <tr>
                    <th scope="row">{{ row.code }}</th>
                    <td>{{ row.rate ? number(row.rate.exchange_rate) : '—' }}</td>
                  </tr>
                }
              </tbody>
            </table>
            @if (updated(); as date) {
              <p class="muted small">{{ 'Cours du {date}' | t: { date } }}</p>
            }
          } @else {
            <p class="muted">{{ 'Chargement…' | t }}</p>
          }
          <nj-attribution [status]="s" />
        }
      </div>
    </ng-template>

    <ng-template uiWidgetBack>
      <form class="convert" (submit)="$event.preventDefault(); convert()">
        <ui-text-field [label]="'Montant' | t" type="number" name="amount" [ngModel]="amount()" (ngModelChange)="amount.set(+$event)" />
        <div class="pair">
          <ui-select [label]="'De' | t" [options]="currencyOptions" name="from" [ngModel]="from()" (ngModelChange)="from.set($event)" />
          <button uiButton type="button" variant="ghost" size="sm" iconOnly icon="nj:right-left" [attr.aria-label]="'Inverser' | t" (click)="swap()"></button>
          <ui-select [label]="'Vers' | t" [options]="currencyOptions" name="to" [ngModel]="to()" (ngModelChange)="to.set($event)" />
        </div>
        <button uiButton type="submit" size="sm" [loading]="converting()" [disabled]="!(amount() > 0) || from() === to()">{{ 'Convertir' | t }}</button>
        @if (conversion(); as c) {
          <p class="result">{{ number(c.old_amount) }} {{ c.old_currency }} = <strong>{{ number(c.new_amount) }} {{ c.new_currency }}</strong></p>
        }
        @if (convertError(); as e) {
          <p class="muted">{{ e }}</p>
        }
      </form>
    </ng-template>

    <ng-template uiWidgetSettings>
      <div class="settings">
        <ui-select [label]="'Devise de référence' | t" [options]="currencyOptions" [ngModel]="base()" (ngModelChange)="ctx.updateConfig({ base: $event })" />
        <ui-text-field [label]="'Devises affichées' | t" [hint]="'Codes séparés par des virgules, quatre au plus (ex. USD, GBP, CHF).' | t"
                       [ngModel]="targetsText()" (ngModelChange)="ctx.updateConfig({ targets: $event })" />
      </div>
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: 1fr auto auto; gap: .4rem; block-size: 100%; min-block-size: 0; }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
    .small { font-size: .75rem; }
    table { border-collapse: collapse; inline-size: 100%; align-self: start; font-variant-numeric: tabular-nums; }
    caption { text-align: start; font-size: .85rem; color: var(--ui-color-text-muted); padding-block-end: .25rem; }
    th, td { padding: .3rem 0; border-block-end: 1px solid var(--ui-color-border, rgb(255 255 255 / .1)); }
    th { text-align: start; font-weight: 600; }
    td { text-align: end; font-size: 1.05rem; }
    .convert { display: grid; gap: .6rem; align-content: start; }
    .pair { display: grid; grid-template-columns: 1fr auto 1fr; align-items: end; gap: .4rem; }
    .result { margin: 0; font-size: 1.05rem; }
    .settings { display: grid; gap: 1rem; }
  `,
})
export class ExchangeWidget {
  protected readonly ctx = injectUiWidgetContext<ExchangeConfig>();
  private readonly api = inject(NinjasApi);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);
  protected readonly currencyOptions: UiSelectOption<string>[] = CURRENCIES.map((c) => ({ value: c, label: c }));

  protected readonly base = computed(() => {
    const base = (this.ctx.config().base ?? '').toUpperCase();
    return /^[A-Z]{3}$/.test(base) ? base : 'EUR';
  });
  protected readonly targetsText = computed(() => this.ctx.config().targets ?? DEFAULT_TARGETS);
  /** Codes valides, sans doublon ni la devise de référence, quatre au plus. */
  protected readonly targets = computed(() => {
    const codes = this.targetsText().toUpperCase().split(/[\s,;]+/).filter((c) => /^[A-Z]{3}$/.test(c) && c !== this.base());
    return [...new Set(codes)].slice(0, MAX_TARGETS);
  });

  protected readonly status = rxResource({ stream: () => this.api.status() });
  protected readonly rates = rxResource<readonly Row[], { base: string; targets: readonly string[] } | undefined>({
    params: () => (this.status.value()?.configured ? { base: this.base(), targets: this.targets() } : undefined),
    stream: ({ params }) => {
      if (params.targets.length === 0) {
        return of([]);
      }
      // Une devise en erreur n'empêche pas les autres de s'afficher.
      const rows: Observable<Row>[] = params.targets.map((code) =>
        this.api.exchangeRate(params.base, code).pipe(
          map((rate): Row => ({ code, rate })),
          catchError(() => of<Row>({ code, rate: null })),
        ),
      );
      return forkJoin(rows).pipe(
        map((list) => {
          if (list.every((r) => r.rate === null)) {
            throw new Error('all failed');
          }
          return list;
        }),
      );
    },
  });
  protected readonly updated = computed(() => {
    const stamp = this.rates.value()?.find((r) => r.rate)?.rate?.timestamp;
    return stamp ? new Intl.DateTimeFormat(this.i18n.locale(), { dateStyle: 'medium' }).format(new Date(stamp * 1000)) : null;
  });

  protected readonly amount = signal(100);
  protected readonly from = signal('EUR');
  protected readonly to = signal('USD');
  protected readonly converting = signal(false);
  protected readonly conversion = signal<Conversion | null>(null);
  protected readonly convertError = signal<string | null>(null);

  protected swap(): void {
    const from = this.from();
    this.from.set(this.to());
    this.to.set(from);
  }

  protected convert(): void {
    this.converting.set(true);
    this.convertError.set(null);
    this.api.convert(this.from(), this.to(), this.amount()).subscribe({
      next: (c) => {
        this.conversion.set(c);
        this.converting.set(false);
      },
      error: (e: unknown) => {
        this.conversion.set(null);
        this.convertError.set(this.error(e));
        this.converting.set(false);
      },
    });
  }

  protected number(value: number): string {
    return this.i18n.number(value, { maximumFractionDigits: value >= 100 ? 2 : 4 });
  }

  protected error(e: unknown): string {
    return errorMessage(e, this.t('API Ninjas est injoignable pour le moment.'));
  }
}
