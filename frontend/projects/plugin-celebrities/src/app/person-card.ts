import { ChangeDetectionStrategy, Component, inject, input, output } from '@angular/core';
import { RouterLink } from '@angular/router';
import { UiButton } from 'ic-angular-uikit';
import { TmdbClient, TranslatePipe } from 'icc-sdk';
import { Celebrity, DEPARTMENTS } from './api';

/** Carte d'une personnalité : photo, nom, métier, titres connus, bouton Suivre. */
@Component({
  selector: 'celeb-person-card',
  imports: [RouterLink, TranslatePipe, UiButton],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @let p = person();
    <article class="card">
      <a class="link" [routerLink]="['/p/imperium.celebrities/tmdb', p.id]">
        @if (tmdb.imageUrl(p.profilePath, 'w185'); as src) {
          <img [src]="src" alt="" loading="lazy" width="185" height="278" />
        } @else {
          <span class="nophoto" aria-hidden="true">👤</span>
        }
        <strong class="name">{{ p.name }}</strong>
      </a>
      @if (department(p.department); as dep) {
        <span class="meta">{{ dep | t }}</span>
      }
      @if (p.knownFor.length > 0) {
        <span class="meta known">{{ p.knownFor.join(' · ') }}</span>
      }
      <button uiButton size="sm" [variant]="p.followed ? 'primary' : 'outline'" icon="lucide:star" [disabled]="busy()"
              [attr.aria-pressed]="p.followed" (click)="followToggle.emit(p)"
              [attr.aria-label]="(p.followed ? 'Ne plus suivre {name}' : 'Suivre {name}') | t: { name: p.name }">
        {{ (p.followed ? 'Suivie' : 'Suivre') | t }}
      </button>
    </article>
  `,
  styles: `
    .card { display: grid; gap: .3rem; align-content: start; min-inline-size: 0; }
    .link { display: grid; gap: .3rem; color: inherit; text-decoration: none; }
    .link:hover .name, .link:focus-visible .name { text-decoration: underline; }
    img, .nophoto { inline-size: 100%; block-size: auto; aspect-ratio: 2 / 3; object-fit: cover; border-radius: .5rem; background: var(--ui-color-surface-muted, #222); }
    .nophoto { display: grid; place-items: center; font-size: 2.5rem; }
    .name { line-height: 1.2; }
    .meta { font-size: .8rem; color: var(--ui-color-text-muted); }
    .known { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
  `,
})
export class PersonCard {
  protected readonly tmdb = inject(TmdbClient);

  readonly person = input.required<Celebrity>();
  readonly busy = input(false);
  readonly followToggle = output<Celebrity>();

  protected department(code: string): string | null {
    return DEPARTMENTS[code] ?? null;
  }
}
