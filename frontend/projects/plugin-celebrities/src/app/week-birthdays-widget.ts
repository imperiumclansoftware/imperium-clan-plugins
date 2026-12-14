import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { UiWidgetFront } from 'ic-angular-uikit';
import { I18n, TranslatePipe, provideI18nDomain } from 'icc-sdk';
import { DOMAIN, SheetSummary } from './api';
import { assetUrl } from './asset';

interface WeekItem extends SheetSummary {
  readonly birthday: { readonly date: string; readonly age: number; readonly days: number };
}

interface Week {
  readonly from: string;
  readonly to: string;
  readonly today: string;
  readonly items: readonly WeekItem[];
}

interface Day {
  readonly date: string;
  readonly days: number;
  readonly items: readonly WeekItem[];
}

/**
 * Widget « Anniversaires de la semaine » : célébrités (en vie) nées un jour de la semaine en cours, du lundi au
 * dimanche, regroupées par jour ; aujourd'hui est mis en avant, les jours passés sont atténués.
 */
@Component({
  selector: 'celeb-week-birthdays-widget',
  imports: [RouterLink, TranslatePipe, UiWidgetFront],
  providers: [provideI18nDomain(DOMAIN)],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        @if (week.error()) {
          <p class="muted">{{ 'Les fiches sont indisponibles pour le moment.' | t }}</p>
        } @else if (week.value(); as w) {
          <p class="caption">{{ 'Du {from} au {to}' | t: { from: dayMonth(w.from), to: dayMonth(w.to) } }}</p>
          @if (days().length === 0) {
            <p class="muted">{{ 'Aucun anniversaire cette semaine.' | t }}</p>
          } @else {
            <div class="days">
              @for (day of days(); track day.date) {
                <section class="day" [class.today]="day.days === 0" [class.past]="day.days < 0">
                  <h3>
                    @if (day.days === 0) { {{ 'Aujourd’hui' | t }} } @else { {{ weekday(day.date) }} }
                  </h3>
                  <ul>
                    @for (item of day.items; track item.id) {
                      <li>
                        <a [routerLink]="item.url">
                          @if (asset(item.portraitUrl); as src) {
                            <img [src]="src" alt="" loading="lazy" decoding="async" />
                          } @else {
                            <span class="noimage" aria-hidden="true">{{ initials(item.name) }}</span>
                          }
                          <span class="name">{{ item.name }}</span>
                          <span class="age">{{ '{age} ans' | t: { age: item.birthday.age } }}</span>
                        </a>
                      </li>
                    }
                  </ul>
                </section>
              }
            </div>
          }
        } @else {
          <p class="muted">{{ 'Chargement…' | t }}</p>
        }
      </div>
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: auto 1fr; gap: .5rem; block-size: 100%; min-block-size: 0; }
    .caption { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
    .days { display: grid; gap: .75rem; overflow-y: auto; min-block-size: 0; align-content: start; }
    .day h3 { margin: 0 0 .3rem; font-size: .8rem; font-weight: 600; text-transform: capitalize; color: var(--ui-color-text-muted); }
    .day.today h3 { color: var(--ui-color-primary); }
    .day.past { opacity: .6; }
    ul { list-style: none; margin: 0; padding: 0; display: grid; gap: .35rem; }
    a { display: grid; grid-template-columns: 2.25rem 1fr auto; align-items: center; gap: .6rem; color: inherit; text-decoration: none; border-radius: .4rem; padding: .15rem; }
    a:hover .name, a:focus-visible .name { text-decoration: underline; }
    img, .noimage { inline-size: 2.25rem; block-size: 2.25rem; border-radius: 50%; object-fit: cover; object-position: top; background: var(--ui-color-surface-muted, #222); }
    .noimage { display: grid; place-items: center; font-size: .8rem; font-weight: 600; color: var(--ui-color-text-muted); }
    .name { font-weight: 600; font-size: .9rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .age { font-size: .8rem; color: var(--ui-color-text-muted); white-space: nowrap; }
    .day.today .age { color: var(--ui-color-primary); font-weight: 600; }
  `,
})
export class WeekBirthdaysWidget {
  private readonly http = inject(HttpClient);
  private readonly i18n = inject(I18n);

  protected readonly week = rxResource({
    stream: () => this.http.get<Week>('/api/ext/imperium.celebrities/celebrities/widget/week'),
  });

  /** Jours de la semaine qui ont au moins un anniversaire, dans l'ordre. */
  protected readonly days = computed<Day[]>(() => {
    const days: Day[] = [];
    for (const item of this.week.value()?.items ?? []) {
      const last = days.at(-1);
      if (last?.date === item.birthday.date) {
        days[days.length - 1] = { ...last, items: [...last.items, item] };
      } else {
        days.push({ date: item.birthday.date, days: item.birthday.days, items: [item] });
      }
    }
    return days;
  });

  protected asset(url: string | null): string | null {
    return assetUrl(url);
  }

  protected initials(name: string): string {
    return name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]?.toUpperCase() ?? '').join('');
  }

  /** « 14 déc. » (date du serveur, sans fuseau). */
  protected dayMonth(date: string): string {
    return this.format(date, { day: 'numeric', month: 'short' });
  }

  /** « lundi 14 déc. ». */
  protected weekday(date: string): string {
    return this.format(date, { weekday: 'long', day: 'numeric', month: 'short' });
  }

  private format(date: string, options: Intl.DateTimeFormatOptions): string {
    return new Intl.DateTimeFormat(this.i18n.locale(), { ...options, timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`));
  }
}
