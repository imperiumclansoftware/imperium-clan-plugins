import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { UiButton, UiIcon, UiTextField, UiWidgetBack, UiWidgetFront, UiWidgetSettings, injectUiWidgetContext, fontAwesomeSvg, provideUiIcons } from 'ic-angular-uikit';
import { I18n, TranslatePipe, i18nKey, provideI18nDomain } from 'icc-sdk';
import { faCloud, faCloudBolt, faCloudRain, faCloudShowersHeavy, faDroplet, faMagnifyingGlass, faMoon, faSmog, faSnowflake, faSun, faWind } from '@fortawesome/free-solid-svg-icons';
import { DOMAIN, NinjasApi, Place, Weather, errorMessage } from './api';
import { Attribution } from './attribution';

/** Lieu choisi pour une instance du widget (enregistré avec la disposition). */
interface WeatherConfig {
  name: string;
  region: string;
  lat: number;
  lon: number;
  timezone: string;
}

/** Lieu par défaut tant que le membre n'en a pas choisi. */
const DEFAULT_PLACE: WeatherConfig = { name: 'Paris', region: 'FR', lat: 48.8566, lon: 2.3522, timezone: 'Europe/Paris' };

/** Conditions d'API Ninjas (champ « weather ») : icône et libellé. */
const CONDITIONS: Readonly<Record<string, { readonly icon: string; readonly label: string }>> = {
  Clear: { icon: 'sun', label: i18nKey('Ciel dégagé') },
  Clouds: { icon: 'cloud', label: i18nKey('Nuageux') },
  Rain: { icon: 'cloud-showers-heavy', label: i18nKey('Pluie') },
  Drizzle: { icon: 'cloud-rain', label: i18nKey('Bruine') },
  Thunderstorm: { icon: 'cloud-bolt', label: i18nKey('Orage') },
  Snow: { icon: 'snowflake', label: i18nKey('Neige') },
  Mist: { icon: 'smog', label: i18nKey('Brume') },
  Fog: { icon: 'smog', label: i18nKey('Brouillard') },
  Haze: { icon: 'smog', label: i18nKey('Brume sèche') },
  Smoke: { icon: 'smog', label: i18nKey('Fumée') },
  Dust: { icon: 'wind', label: i18nKey('Poussière') },
  Sand: { icon: 'wind', label: i18nKey('Sable') },
  Ash: { icon: 'smog', label: i18nKey('Cendres') },
  Squall: { icon: 'wind', label: i18nKey('Rafales') },
  Tornado: { icon: 'wind', label: i18nKey('Tornade') },
};

interface ForecastDay {
  readonly key: string;
  readonly label: string;
  readonly min: number;
  readonly max: number;
  readonly condition: string;
}

/**
 * Widget « Météo » : temps actuel d'un lieu (recto), prévisions sur cinq jours (verso, chargées au retournement
 * seulement : chaque affichage consomme le quota API Ninjas). Lieu cherché dans les réglages (géocodage).
 */
@Component({
  selector: 'nj-weather-widget',
  imports: [Attribution, FormsModule, TranslatePipe, UiButton, UiIcon, UiTextField, UiWidgetBack, UiWidgetFront, UiWidgetSettings],
  providers: [
    provideI18nDomain(DOMAIN),
    provideUiIcons([fontAwesomeSvg([faCloud, faCloudRain, faSmog, faCloudBolt, faCloudShowersHeavy, faSnowflake, faDroplet, faMoon, faMagnifyingGlass, faSun, faWind], 'nj')]),
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        @if (status.value(); as s) {
          @if (!s.configured) {
            <p class="muted">{{ notConfigured }}</p>
          } @else if (current.error()) {
            <p class="muted">{{ error(current.error()) }}</p>
          } @else if (current.value(); as w) {
            <div class="now">
              <ui-icon class="big" [name]="'nj:' + iconOf(w)" />
              <div>
                <p class="temp">{{ degrees(w.temp) }}</p>
                <p class="place">{{ place().name }} <span class="muted">{{ place().region }}</span></p>
                <p class="cond">{{ conditionLabel(w.weather) }}</p>
              </div>
            </div>
            <ul class="facts">
              <li>{{ 'Ressenti {temp}' | t: { temp: degrees(w.feels_like) } }}</li>
              <li>{{ 'Min. {min} · max. {max}' | t: { min: degrees(w.min_temp), max: degrees(w.max_temp) } }}</li>
              <li><ui-icon name="nj:droplet" /> {{ w.humidity }} %</li>
              <li><ui-icon name="nj:wind" /> {{ windKmh(w.wind_speed) }}</li>
              @if (w.sunrise && w.sunset) {
                <li><ui-icon name="nj:sun" /> {{ time(w.sunrise) }} <ui-icon name="nj:moon" /> {{ time(w.sunset) }}</li>
              }
            </ul>
          } @else {
            <p class="muted">{{ 'Chargement…' | t }}</p>
          }
          <nj-attribution [status]="s" />
        }
      </div>
    </ng-template>

    <ng-template uiWidgetBack>
      <div class="widget">
        <p class="caption">{{ 'Prévisions · {place}' | t: { place: place().name } }}</p>
        @if (forecast.error()) {
          <p class="muted">{{ error(forecast.error()) }}</p>
        } @else if (days(); as list) {
          <ul class="days">
            @for (d of list; track d.key) {
              <li>
                <span class="day">{{ d.label }}</span>
                <ui-icon [name]="'nj:' + (conditions[d.condition]?.icon ?? 'cloud')" [attr.aria-label]="conditionLabel(d.condition)" />
                <span class="range">{{ degrees(d.min) }} / <strong>{{ degrees(d.max) }}</strong></span>
              </li>
            }
          </ul>
        } @else {
          <p class="muted">{{ 'Chargement…' | t }}</p>
        }
        @if (status.value(); as s) { <nj-attribution [status]="s" /> }
      </div>
    </ng-template>

    <ng-template uiWidgetSettings>
      <form class="settings" (submit)="$event.preventDefault(); search()">
        <ui-text-field [label]="'Ville' | t" [hint]="'Lieu actuel : {place}' | t: { place: place().name + ', ' + place().region }"
                       [ngModel]="query()" (ngModelChange)="query.set($event)" name="city" />
        <button uiButton type="submit" variant="secondary" size="sm" icon="nj:magnifying-glass" [loading]="searching()" [disabled]="query().trim().length < 2">{{ 'Chercher' | t }}</button>
      </form>
      @if (searchError(); as e) {
        <p class="muted">{{ e }}</p>
      }
      @if (results(); as list) {
        <ul class="results">
          @for (p of list; track $index) {
            <li><button type="button" class="result" (click)="choose(p)">{{ p.name }}<span class="muted">{{ regionOf(p) }}</span></button></li>
          } @empty {
            <li class="muted">{{ 'Aucun lieu trouvé.' | t }}</li>
          }
        </ul>
      }
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: 1fr auto; gap: .5rem; block-size: 100%; min-block-size: 0; }
    .widget:has(.caption) { grid-template-rows: auto 1fr auto; }
    .caption { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
    .now { display: flex; align-items: center; gap: 1rem; }
    .big { font-size: 3.25rem; flex: none; }
    .now p { margin: 0; }
    .temp { font-size: 2.2rem; font-weight: 700; line-height: 1; }
    .place { font-weight: 600; }
    .cond { color: var(--ui-color-text-muted); }
    .facts { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: .3rem 1rem; font-size: .85rem; color: var(--ui-color-text-muted); align-self: end; }
    .facts li { display: inline-flex; align-items: center; gap: .25rem; }
    .days { list-style: none; margin: 0; padding: 0; display: grid; gap: .35rem; overflow-y: auto; min-block-size: 0; }
    .days li { display: grid; grid-template-columns: 1fr auto auto; align-items: center; gap: .75rem; }
    .day { text-transform: capitalize; }
    .range { font-variant-numeric: tabular-nums; }
    .settings { display: grid; gap: .5rem; justify-items: start; }
    .settings ui-text-field { justify-self: stretch; }
    .results { list-style: none; margin: .5rem 0 0; padding: 0; display: grid; gap: .25rem; }
    .result { inline-size: 100%; display: flex; justify-content: space-between; gap: .5rem; padding: .4rem .6rem; border: 1px solid var(--ui-color-border, rgb(255 255 255 / .15));
      border-radius: .4rem; background: none; color: inherit; font: inherit; text-align: start; cursor: pointer; }
    .result:hover, .result:focus-visible { background: var(--ui-color-surface-muted, rgb(255 255 255 / .06)); }
  `,
})
export class WeatherWidget {
  protected readonly ctx = injectUiWidgetContext<WeatherConfig>();
  private readonly api = inject(NinjasApi);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);
  protected readonly conditions = CONDITIONS;
  protected readonly notConfigured = this.t('Le service API Ninjas n’est pas encore configuré : un administrateur doit renseigner la clé d’API (Administration › Plugins › API Ninjas › Réglages).');

  /** Lieu effectif : celui des réglages s'il est complet, sinon Paris. */
  protected readonly place = computed<WeatherConfig>(() => {
    const c = this.ctx.config();
    return typeof c.lat === 'number' && typeof c.lon === 'number' && c.name
      ? { name: c.name, region: c.region ?? '', lat: c.lat, lon: c.lon, timezone: c.timezone ?? '' }
      : DEFAULT_PLACE;
  });

  protected readonly status = rxResource({ stream: () => this.api.status() });
  protected readonly current = rxResource({
    params: () => (this.status.value()?.configured ? { lat: this.place().lat, lon: this.place().lon } : undefined),
    stream: ({ params }) => this.api.weather(params.lat, params.lon),
  });
  /** Prévisions : seulement quand le verso est affiché. */
  protected readonly forecast = rxResource({
    params: () => (this.ctx.flipped() && this.status.value()?.configured ? { lat: this.place().lat, lon: this.place().lon } : undefined),
    stream: ({ params }) => this.api.forecast(params.lat, params.lon),
  });

  /** Pas de 3 heures regroupés par jour (fuseau du lieu) : minimum, maximum et condition la plus fréquente. */
  protected readonly days = computed<readonly ForecastDay[] | undefined>(() => {
    const steps = this.forecast.value();
    if (!steps) {
      return undefined;
    }
    const zone = this.zone();
    const keyOf = new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' });
    const labelOf = new Intl.DateTimeFormat(this.i18n.locale(), { timeZone: zone, weekday: 'long', day: 'numeric' });
    const days = new Map<string, { label: string; min: number; max: number; counts: Map<string, number> }>();
    for (const step of steps) {
      if (typeof step.timestamp !== 'number') {
        continue;
      }
      const date = new Date(step.timestamp * 1000);
      const key = keyOf.format(date);
      const day = days.get(key) ?? { label: labelOf.format(date), min: Infinity, max: -Infinity, counts: new Map<string, number>() };
      day.min = Math.min(day.min, step.min_temp ?? step.temp);
      day.max = Math.max(day.max, step.max_temp ?? step.temp);
      const condition = step.weather ?? '';
      day.counts.set(condition, (day.counts.get(condition) ?? 0) + 1);
      days.set(key, day);
    }
    return [...days.entries()].slice(0, 5).map(([key, d]) => ({
      key,
      label: d.label,
      min: d.min,
      max: d.max,
      condition: [...d.counts.entries()].sort((a, b) => b[1] - a[1])[0]?.[0] ?? '',
    }));
  });

  protected readonly query = signal('');
  protected readonly searching = signal(false);
  protected readonly results = signal<readonly Place[] | null>(null);
  protected readonly searchError = signal<string | null>(null);

  protected search(): void {
    const city = this.query().trim();
    if (city.length < 2) {
      return;
    }
    this.searching.set(true);
    this.searchError.set(null);
    this.api.geocode(city).subscribe({
      next: (places) => {
        this.results.set(places.slice(0, 6));
        this.searching.set(false);
      },
      error: (e: unknown) => {
        this.results.set(null);
        this.searchError.set(this.error(e));
        this.searching.set(false);
      },
    });
  }

  protected choose(place: Place): void {
    this.ctx.updateConfig({
      name: place.name,
      region: this.regionOf(place),
      lat: Math.round(place.latitude * 10000) / 10000,
      lon: Math.round(place.longitude * 10000) / 10000,
      timezone: place.timezone ?? '',
    });
    this.results.set(null);
    this.query.set('');
  }

  protected regionOf(place: Place): string {
    return [place.admin1_name ?? place.state, place.country].filter((v): v is string => !!v).join(', ');
  }

  protected iconOf(w: Weather): string {
    if (w.weather === 'Clear' && (w.is_day === false || w.is_day === 0)) {
      return 'moon';
    }
    return CONDITIONS[w.weather ?? '']?.icon ?? 'cloud';
  }

  protected conditionLabel(condition: string | undefined): string {
    const known = CONDITIONS[condition ?? ''];
    return known ? this.t(known.label) : (condition ?? '');
  }

  protected degrees(value: number): string {
    return `${this.i18n.number(Math.round(value))} °C`;
  }

  protected windKmh(metersPerSecond: number): string {
    return `${this.i18n.number(Math.round(metersPerSecond * 3.6))} km/h`;
  }

  /** Heure locale du lieu (fuseau donné par le géocodage), sinon celle du navigateur. */
  protected time(unix: number): string {
    return new Intl.DateTimeFormat(this.i18n.locale(), { timeZone: this.zone(), hour: '2-digit', minute: '2-digit' }).format(new Date(unix * 1000));
  }

  protected error(e: unknown): string {
    return errorMessage(e, this.t('API Ninjas est injoignable pour le moment.'));
  }

  private zone(): string | undefined {
    const zone = this.place().timezone;
    if (!zone) {
      return undefined;
    }
    try {
      new Intl.DateTimeFormat('en', { timeZone: zone });
      return zone;
    } catch {
      return undefined;
    }
  }
}
