import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { UiButton, UiSelect, UiSelectOption, UiWidgetFront, UiWidgetSettings, injectUiWidgetContext, fontAwesomeSvg, provideUiIcons } from 'ic-angular-uikit';
import { I18n, TranslatePipe, i18nKey, provideI18nDomain } from 'icc-sdk';
import { faEye, faRotate } from '@fortawesome/free-solid-svg-icons';
import { DOMAIN, DailyItem, DailyKind, NinjasApi, errorMessage } from './api';
import { Attribution } from './attribution';

interface DailyConfig {
  kind: DailyKind;
}

/** Types proposés : libellé, et s'il existe une variante au hasard (« Un autre »). */
const KINDS: Readonly<Record<DailyKind, { readonly label: string; readonly random: boolean }>> = {
  facts: { label: i18nKey('Fait du jour'), random: true },
  jokes: { label: i18nKey('Blague du jour'), random: true },
  riddles: { label: i18nKey('Devinette'), random: true },
  trivia: { label: i18nKey('Question de culture générale'), random: true },
  advice: { label: i18nKey('Conseil'), random: true },
  history: { label: i18nKey('Ce jour-là dans l’histoire'), random: false },
};

/**
 * Widget « Le saviez-vous ? » : fait, blague, devinette, question de culture générale, conseil ou événement
 * historique du jour (au choix pour chaque widget). Réponse des devinettes et questions masquée jusqu'au clic.
 */
@Component({
  selector: 'nj-daily-widget',
  imports: [Attribution, FormsModule, TranslatePipe, UiButton, UiSelect, UiWidgetFront, UiWidgetSettings],
  providers: [provideI18nDomain(DOMAIN), provideUiIcons([fontAwesomeSvg([faEye, faRotate], 'nj')])],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        <p class="caption">{{ label() }}</p>
        @if (status.value(); as s) {
          @if (!s.configured) {
            <p class="muted">{{ 'Le service API Ninjas n’est pas encore configuré : un administrateur doit renseigner la clé d’API (Administration › Plugins › API Ninjas › Réglages).' | t }}</p>
          } @else if (item.error()) {
            <p class="muted">{{ error() }}</p>
          } @else if (item.value(); as i) {
            <div class="body" lang="en">
              @if (i.fact) { <p>{{ i.fact }}</p> }
              @if (i.joke) { <p>{{ i.joke }}</p> }
              @if (i.advice) { <p>{{ i.advice }}</p> }
              @if (i.event) { <p><strong>{{ i.year }}</strong> — {{ i.event }}</p> }
              @if (i.question) {
                @if (i.title) { <p class="title">{{ i.title }}</p> }
                <p>{{ i.question }}</p>
                @if (revealed()) {
                  <p class="answer">{{ i.answer }}</p>
                }
              }
            </div>
          } @else {
            <p class="muted">{{ 'Chargement…' | t }}</p>
          }
          <div class="foot">
            <nj-attribution [status]="s" />
            <span class="actions">
              @if (item.value()?.question && !revealed()) {
                <button uiButton variant="ghost" size="sm" icon="nj:eye" (click)="revealed.set(true)">{{ 'Voir la réponse' | t }}</button>
              }
              @if (s.configured && canDrawAnother()) {
                <button uiButton variant="ghost" size="sm" icon="nj:rotate" [loading]="item.isLoading()" (click)="another()">{{ 'Au hasard' | t }}</button>
              }
            </span>
          </div>
        }
      </div>
    </ng-template>

    <ng-template uiWidgetSettings>
      <ui-select [label]="'Contenu' | t" [options]="kindOptions()" [ngModel]="kind()" (ngModelChange)="ctx.updateConfig({ kind: $event })" />
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: auto 1fr auto; gap: .5rem; block-size: 100%; min-block-size: 0; }
    .caption { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    .body { overflow-y: auto; min-block-size: 0; align-self: center; }
    .body p { margin: 0 0 .4rem; font-size: 1.05rem; line-height: 1.45; }
    .title { font-weight: 600; }
    .answer { padding: .4rem .6rem; border-radius: .4rem; background: var(--ui-color-surface-muted, rgb(255 255 255 / .06)); }
    .foot { display: flex; align-items: center; justify-content: space-between; gap: .5rem; flex-wrap: wrap; }
    .actions { display: flex; gap: .25rem; }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
  `,
})
export class DailyWidget {
  protected readonly ctx = injectUiWidgetContext<DailyConfig>();
  private readonly api = inject(NinjasApi);
  private readonly t = inject(I18n).scope(DOMAIN);

  protected readonly kind = computed<DailyKind>(() => {
    const kind = this.ctx.config().kind;
    return kind && kind in KINDS ? kind : 'facts';
  });
  protected readonly label = computed(() => this.t(KINDS[this.kind()].label));
  protected readonly canDrawAnother = computed(() => KINDS[this.kind()].random);
  /** 0 : contenu du jour ; au-delà, un au hasard à chaque clic. */
  private readonly draw = signal(0);
  protected readonly revealed = signal(false);

  protected readonly status = rxResource({ stream: () => this.api.status() });
  protected readonly item = rxResource<DailyItem, { kind: DailyKind; draw: number } | undefined>({
    params: () => (this.status.value()?.configured ? { kind: this.kind(), draw: this.draw() } : undefined),
    stream: ({ params }) => this.api.daily(params.kind, params.draw > 0),
  });
  protected readonly error = computed(() => errorMessage(this.item.error(), this.t('API Ninjas est injoignable pour le moment.')));
  protected readonly kindOptions = computed<UiSelectOption<string>[]>(() =>
    (Object.keys(KINDS) as DailyKind[]).map((k) => ({ value: k, label: this.t(KINDS[k].label) })),
  );

  protected another(): void {
    this.revealed.set(false);
    this.draw.update((n) => n + 1);
  }
}
