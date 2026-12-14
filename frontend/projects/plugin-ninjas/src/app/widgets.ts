import { DailyWidget } from './daily-widget';
import { ExchangeWidget } from './exchange-widget';
import { QuoteWidget } from './quote-widget';
import { WeatherWidget } from './weather-widget';

/**
 * Module exposé « ./widgets » (frontend.widgetsModule de plugin.json) : composants des widgets du tableau de bord,
 * par code déclaré dans frontend.widgets.
 */
export const widgets = {
  quote: QuoteWidget,
  weather: WeatherWidget,
  daily: DailyWidget,
  exchange: ExchangeWidget,
};
