import { CelebritiesWidget } from './celebrities-widget';
import { KeyFiguresWidget } from './key-figures-widget';
import { StatsWidget } from './stats-widget';
import { WeekBirthdaysWidget } from './week-birthdays-widget';

/** Module exposé « ./widgets » (frontend.widgetsModule de plugin.json) : widgets du tableau de bord, par code. */
export const widgets = {
  celebrities: CelebritiesWidget,
  'week-birthdays': WeekBirthdaysWidget,
  stats: StatsWidget,
  'key-figures': KeyFiguresWidget,
};
