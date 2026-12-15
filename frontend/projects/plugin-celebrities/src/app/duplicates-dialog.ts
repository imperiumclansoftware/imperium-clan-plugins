import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { UiAlert, UiBadge, UiButton, UiCheckbox, UiDialog, UiDialogFooter, UiLoader } from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { DOMAIN, DuplicateScan, GalleryImage, IMAGE_SOURCES, SheetsApi, apiError } from './api';
import { AssetPipe } from './asset';

/**
 * Nettoyage des doublons d'une galerie : le serveur propose des groupes (image conservée + copies) et les copies
 * refusées car déjà présentes ; le membre décoche ce qu'il veut garder, puis confirme la suppression.
 */
@Component({
  selector: 'celeb-duplicates-dialog',
  imports: [AssetPipe, TranslatePipe, UiAlert, UiBadge, UiButton, UiCheckbox, UiDialog, UiDialogFooter, UiLoader],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ui-dialog [title]="'Doublons de la galerie' | t" size="lg" [open]="true" (closed)="closed.emit()">
      @if (error(); as e) {
        <ui-alert tone="danger">{{ e }}</ui-alert>
      }
      @if (analyzing(); as left) {
        <ui-loader [label]="'Analyse des images : {count} restante(s)…' | t: { count: left }" />
      } @else if (scan(); as s) {
        @if (s.groups.length === 0 && s.failed.length === 0) {
          <p>{{ 'Aucun doublon dans cette galerie.' | t }}</p>
        } @else {
          <p class="muted">{{ 'Même photo arrivée par plusieurs sources ou dans plusieurs tailles : la première image de chaque groupe est conservée (le portrait, sinon la plus grande). Décochez les images à garder.' | t }}</p>
          <ul class="groups">
            @for (group of s.groups; track group.keep.id) {
              <li class="group">
                <figure class="item keep">
                  <img [src]="(group.keep.thumbUrl ?? '') | asset" alt="" loading="lazy" />
                  <figcaption>
                    <ui-badge tone="success" pill>{{ 'Conservée' | t }}</ui-badge>
                    <span class="meta">{{ describe(group.keep) }}</span>
                  </figcaption>
                </figure>
                @for (image of group.remove; track image.id) {
                  <figure class="item">
                    <img [src]="(image.thumbUrl ?? '') | asset" alt="" loading="lazy" />
                    <figcaption>
                      <ui-checkbox [checked]="selected().has(image.id)" (checkedChange)="toggle(image.id, $event)">{{ 'Supprimer' | t }}</ui-checkbox>
                      <span class="meta">{{ describe(image) }}</span>
                    </figcaption>
                  </figure>
                }
              </li>
            }
          </ul>
          @if (s.failed.length > 0) {
            <ui-checkbox [checked]="failedSelected()" (checkedChange)="toggleFailed($event)">
              {{ 'Supprimer les {count} copies refusées car déjà dans la galerie' | t: { count: s.failed.length } }}
            </ui-checkbox>
          }
        }
      } @else if (!error()) {
        <ui-loader [label]="'Recherche des doublons…' | t" />
      }
      <footer uiDialogFooter>
        <button uiButton variant="ghost" (click)="closed.emit()">{{ 'Annuler' | t }}</button>
        <button uiButton variant="danger" icon="fa:trash-can" [loading]="removing()" [disabled]="count() === 0 || removing()" (click)="remove()">
          {{ 'Supprimer {count} image(s)' | t: { count: count() } }}
        </button>
      </footer>
    </ui-dialog>
  `,
  styles: `
    .groups { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: 1rem; }
    .group { display: flex; flex-wrap: wrap; gap: .75rem; padding-block-end: 1rem; border-block-end: 1px solid var(--ui-color-border, #444); }
    .item { margin: 0; inline-size: 9rem; display: grid; gap: .35rem; }
    .item img { inline-size: 100%; aspect-ratio: 1; object-fit: cover; border-radius: .5rem; background: var(--ui-color-surface-muted, #222); }
    .keep img { outline: 2px solid var(--ui-color-success, #3a3); }
    figcaption { display: grid; gap: .25rem; font-size: .85rem; }
    .meta, .muted { color: var(--ui-color-text-muted); }
  `,
})
export class DuplicatesDialog implements OnInit {
  private readonly api = inject(SheetsApi);
  private readonly t = inject(I18n).scope(DOMAIN);
  private readonly destroyRef = inject(DestroyRef);

  readonly sheetId = input.required<string>();
  readonly closed = output();
  /** Images supprimées (nombre). */
  readonly removed = output<number>();

  protected readonly scan = signal<DuplicateScan | null>(null);
  protected readonly error = signal<string | null>(null);
  protected readonly selected = signal<ReadonlySet<string>>(new Set());
  protected readonly failedSelected = signal(true);
  protected readonly removing = signal(false);
  protected readonly count = computed(() => this.selected().size + (this.failedSelected() ? (this.scan()?.failed.length ?? 0) : 0));

  /** Images restant à analyser (première analyse d'une grande galerie, faite par tranches côté serveur). */
  protected readonly analyzing = signal(0);

  ngOnInit(): void {
    this.load();
  }

  /** Rappelle l'analyse tant que le serveur signale des images en attente (chaque appel en traite une tranche). */
  private load(): void {
    this.api.duplicates(this.sheetId()).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (scan) => {
        if (scan.pending > 0) {
          this.analyzing.set(scan.pending);
          this.load();
          return;
        }
        this.analyzing.set(0);
        this.scan.set(scan);
        this.selected.set(new Set(scan.groups.flatMap((g) => g.remove.map((i) => i.id))));
      },
      error: (e: unknown) => {
        this.analyzing.set(0);
        this.error.set(apiError(e, this.t('Recherche des doublons impossible pour le moment.')));
      },
    });
  }

  protected describe(image: GalleryImage): string {
    const size = image.width && image.height ? ` · ${image.width}×${image.height}` : '';
    return this.t(IMAGE_SOURCES[image.source]) + size;
  }

  protected toggle(id: string, checked: boolean): void {
    this.selected.update((set) => {
      const next = new Set(set);
      if (checked) next.add(id);
      else next.delete(id);
      return next;
    });
  }

  protected toggleFailed(checked: boolean): void {
    this.failedSelected.set(checked);
  }

  protected remove(): void {
    const ids = [...this.selected(), ...(this.failedSelected() ? (this.scan()?.failed ?? []).map((i) => i.id) : [])];
    if (ids.length === 0) return;
    this.removing.set(true);
    this.api.removeDuplicates(this.sheetId(), ids).subscribe({
      next: (r) => {
        this.removing.set(false);
        this.removed.emit(r.removed);
      },
      error: (e: unknown) => {
        this.removing.set(false);
        this.error.set(apiError(e, this.t('Suppression impossible pour le moment.')));
      },
    });
  }
}
