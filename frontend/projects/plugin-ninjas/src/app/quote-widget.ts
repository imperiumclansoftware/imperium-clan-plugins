import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { UiButton, UiWidgetFront, fontAwesomeSvg, provideUiIcons } from 'ic-angular-uikit';
import { I18n, TranslatePipe, provideI18nDomain } from 'icc-sdk';
import { faRotate } from '@fortawesome/free-solid-svg-icons';
import { DOMAIN, NinjasApi, errorMessage } from './api';
import { Attribution } from './attribution';

/** Widget « Citation du jour » : citation du jour d'API Ninjas, une autre au hasard d'un clic. */
@Component({
  selector: 'nj-quote-widget',
  imports: [Attribution, TranslatePipe, UiButton, UiWidgetFront],
  providers: [provideI18nDomain(DOMAIN), provideUiIcons([fontAwesomeSvg([faRotate], 'nj')])],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-template uiWidgetFront>
      <div class="widget">
        @if (status.value(); as s) {
          @if (!s.configured) {
            <p class="muted">{{ 'Le service API Ninjas n’est pas encore configuré : un administrateur doit renseigner la clé d’API (Administration › Plugins › API Ninjas › Réglages).' | t }}</p>
          } @else if (quote.error()) {
            <p class="muted">{{ error() }}</p>
          } @else if (quote.value(); as q) {
            <figure>
              <blockquote lang="en">{{ q.quote }}</blockquote>
              <figcaption>— {{ q.author }}@if (q.work) { , <cite>{{ q.work }}</cite> }</figcaption>
            </figure>
          } @else {
            <p class="muted">{{ 'Chargement…' | t }}</p>
          }
          <div class="foot">
            <nj-attribution [status]="s" />
            @if (s.configured) {
              <button uiButton variant="ghost" size="sm" icon="nj:rotate" [loading]="quote.isLoading()" (click)="another()">{{ 'Une autre' | t }}</button>
            }
          </div>
        }
      </div>
    </ng-template>
  `,
  styles: `
    .widget { display: grid; grid-template-rows: 1fr auto; gap: .5rem; block-size: 100%; min-block-size: 0; }
    figure { margin: 0; align-self: center; overflow-y: auto; min-block-size: 0; }
    blockquote { margin: 0; font-size: 1.1rem; line-height: 1.45; font-style: italic; }
    blockquote::before { content: '“'; } blockquote::after { content: '”'; }
    figcaption { margin-block-start: .5rem; color: var(--ui-color-text-muted); font-size: .9rem; }
    .foot { display: flex; align-items: center; justify-content: space-between; gap: .5rem; }
    .muted { margin: 0; color: var(--ui-color-text-muted); }
  `,
})
export class QuoteWidget {
  private readonly api = inject(NinjasApi);
  private readonly t = inject(I18n).scope(DOMAIN);

  /** 0 : citation du jour ; au-delà, une au hasard à chaque clic. */
  private readonly draw = signal(0);
  protected readonly status = rxResource({ stream: () => this.api.status() });
  protected readonly quote = rxResource({
    params: () => (this.status.value()?.configured ? { draw: this.draw() } : undefined),
    stream: ({ params }) => this.api.quote(params.draw > 0),
  });
  protected readonly error = computed(() => errorMessage(this.quote.error(), this.t('API Ninjas est injoignable pour le moment.')));

  protected another(): void {
    this.draw.update((n) => n + 1);
  }
}
