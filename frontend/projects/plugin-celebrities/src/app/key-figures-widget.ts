import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { UiWidgetFront } from 'ic-angular-uikit';
import { I18n, TranslatePipe, provideI18nDomain } from 'icc-sdk';
import { DOMAIN } from './api';

/** GET /celebrities/widget/stats/summary. */
interface Summary {
  readonly total: number;
  readonly living: number;
  readonly deceased: number;
  readonly genders: { readonly female: number; readonly male: number; readonly other: number };
  readonly averageAge: number | null;
  readonly medianAge: number | null;
  readonly youngest: number | null;
  readonly oldest: number | null;
  readonly averageHeight: { readonly female: number | null; readonly male: number | null };
  readonly nationalities: number;
  readonly images: number;
}

interface Figure {
  readonly label: string;
  readonly value: string;
  readonly detail?: string;
}

/** Widget « Chiffres clés des célébrités » : effectifs, âges, tailles moyennes, nationalités, images. */
@Component({
  selector: 'celeb-key-figures-widget',
  imports: [TranslatePipe, UiWidgetFront],
  providers: [provideI18nDomain(DOMAIN)],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      @if (summary.error()) {
        <p class="muted">{{ 'Les statistiques sont indisponibles pour le moment.' | t }}</p>
      } @else if (figures(); as list) {
        <dl class="figures">
          @for (f of list; track f.label) {
            <div class="figure">
              <dt>{{ f.label }}</dt>
              <dd>
                <span class="value">{{ f.value }}</span>
                @if (f.detail) { <span class="detail">{{ f.detail }}</span> }
              </dd>
            </div>
          }
        </dl>
      } @else {
        <p class="muted">{{ 'Chargement…' | t }}</p>
      }
    </ng-template>
  `,
  styles: `
    .figures { display: grid; grid-template-columns: repeat(auto-fill, minmax(9rem, 1fr)); gap: .5rem; margin: 0; }
    .figure { padding: .5rem .75rem; border: 1px solid var(--ui-color-border); border-radius: var(--ui-radius-md, .5rem); background: var(--ui-color-surface); }
    dt { font-size: .8rem; color: var(--ui-color-text-muted); }
    dd { display: grid; margin: .15rem 0 0; }
    .value { font-size: 1.35rem; font-weight: 600; font-variant-numeric: tabular-nums; }
    .detail { font-size: .75rem; color: var(--ui-color-text-muted); }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
  `,
})
export class KeyFiguresWidget {
  private readonly http = inject(HttpClient);
  private readonly i18n = inject(I18n);
  private readonly t = this.i18n.scope(DOMAIN);

  protected readonly summary = rxResource({
    stream: () => this.http.get<Summary>('/api/ext/imperium.celebrities/celebrities/widget/stats/summary'),
  });

  protected readonly figures = computed<Figure[] | null>(() => {
    const s = this.summary.value();
    if (!s) return null;
    const n = new Intl.NumberFormat(this.i18n.locale(), { maximumFractionDigits: 1 });
    const pct = new Intl.NumberFormat(this.i18n.locale(), { style: 'percent', maximumFractionDigits: 0 });
    const share = (v: number): string => (s.total ? pct.format(v / s.total) : '—');
    const years = (v: number | null): string => (v === null ? '—' : this.t('{age} ans', { age: n.format(v) }));
    const cm = (v: number | null): string => (v === null ? '—' : `${n.format(v)} cm`);
    return [
      { label: this.t('Fiches'), value: n.format(s.total), detail: this.t('{living} en vie · {deceased} décédée(s)', { living: s.living, deceased: s.deceased }) },
      { label: this.t('Femmes'), value: share(s.genders.female), detail: n.format(s.genders.female) },
      { label: this.t('Hommes'), value: share(s.genders.male), detail: n.format(s.genders.male) },
      { label: this.t('Âge moyen'), value: years(s.averageAge), detail: this.t('Médian : {age}', { age: years(s.medianAge) }) },
      { label: this.t('Âges extrêmes'), value: s.youngest === null ? '—' : `${s.youngest} – ${s.oldest}`, detail: this.t('Personnes en vie') },
      { label: this.t('Taille moyenne des femmes'), value: cm(s.averageHeight.female) },
      { label: this.t('Taille moyenne des hommes'), value: cm(s.averageHeight.male) },
      { label: this.t('Nationalités'), value: n.format(s.nationalities) },
      { label: this.t('Images en galerie'), value: n.format(s.images) },
    ];
  });
}
