import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, effect, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { UiAlert, UiButton, UiDialog, UiDialogFooter, UiSelect, UiTextField, UiTextarea } from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { DOMAIN, MediaApi, MediaDetail, MediaInput, MediaKind } from './api';

/** Valeurs du formulaire : texte pour tous les champs (conversion à l'envoi). */
interface FormValues {
  title: string;
  originalTitle: string;
  tagline: string;
  overview: string;
  releaseDate: string;
  endDate: string;
  runtime: string;
  seasons: string;
  episodes: string;
  status: string;
  genres: string;
}

const DATE = /^\d{4}-\d{2}-\d{2}$/;

/**
 * Dialogue de création ou de modification d'une fiche. Les champs modifiés d'une fiche liée à TMDB sont verrouillés
 * côté serveur : ils ne sont plus écrasés par les actualisations.
 */
@Component({
  selector: 'media-item-form',
  imports: [FormsModule, TranslatePipe, UiAlert, UiButton, UiDialog, UiDialogFooter, UiSelect, UiTextField, UiTextarea],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ui-dialog [title]="(item() ? 'Modifier la fiche' : 'Nouvelle fiche') | t" size="lg" [open]="open()" (closed)="closed.emit()">
      @if (open()) {
        <form class="form" (ngSubmit)="save()">
          @if (!item()) {
            <ui-select name="kind" [label]="'Type' | t" [options]="kindOptions" [(ngModel)]="kind" />
          }
          <ui-text-field name="title" [label]="'Titre' | t" required [maxLength]="300" [(ngModel)]="values.title" />
          <ui-text-field name="originalTitle" [label]="'Titre original' | t" [maxLength]="300" [(ngModel)]="values.originalTitle" />
          <ui-text-field name="tagline" [label]="'Accroche' | t" [maxLength]="300" [(ngModel)]="values.tagline" />
          <ui-textarea name="overview" [label]="'Synopsis' | t" [rows]="5" [maxLength]="8000" [(ngModel)]="values.overview" />
          <div class="row">
            <ui-text-field name="releaseDate" type="date" [label]="(kind() === 'tv' ? 'Première diffusion' : 'Date de sortie') | t" [(ngModel)]="values.releaseDate" />
            @if (kind() === 'tv') {
              <ui-text-field name="endDate" type="date" [label]="'Dernière diffusion' | t" [(ngModel)]="values.endDate" />
            }
            <ui-text-field name="runtime" type="number" [label]="(kind() === 'tv' ? 'Durée d’un épisode (min)' : 'Durée (min)') | t" [(ngModel)]="values.runtime" />
          </div>
          @if (kind() === 'tv') {
            <div class="row">
              <ui-text-field name="seasons" type="number" [label]="'Saisons' | t" [(ngModel)]="values.seasons" />
              <ui-text-field name="episodes" type="number" [label]="'Épisodes' | t" [(ngModel)]="values.episodes" />
            </div>
          }
          <div class="row">
            <ui-text-field name="status" [label]="'Statut' | t" [maxLength]="40" [(ngModel)]="values.status" />
            <ui-text-field name="genres" [label]="'Genres' | t" [hint]="'Séparés par des virgules (10 au plus).' | t" [(ngModel)]="values.genres" />
          </div>
          @if (item()?.tmdbId) {
            <p class="hint">{{ 'Les champs modifiés ne seront plus remplacés par les données de TMDB lors des actualisations.' | t }}</p>
          }
          @if (error(); as e) {
            <ui-alert tone="danger">{{ e }}</ui-alert>
          }
        </form>
      }
      <footer uiDialogFooter>
        <button uiButton variant="ghost" (click)="closed.emit()">{{ 'Annuler' | t }}</button>
        <button uiButton icon="fa:floppy-disk" [loading]="saving()" [disabled]="saving() || !values.title.trim()" (click)="save()">{{ 'Enregistrer' | t }}</button>
      </footer>
    </ui-dialog>
  `,
  styles: `
    .form { display: grid; gap: .75rem; }
    .row { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); }
    .hint { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
  `,
})
export class ItemForm {
  private readonly api = inject(MediaApi);
  private readonly t = inject(I18n).scope(DOMAIN);

  readonly open = input(false);
  /** Fiche à modifier ; null pour une création. */
  readonly item = input<MediaDetail | null>(null);
  readonly initialKind = input<MediaKind>('movie');
  readonly saved = output<MediaDetail>();
  readonly closed = output();

  protected readonly kind = signal<MediaKind>('movie');
  protected readonly saving = signal(false);
  protected readonly error = signal<string | null>(null);
  protected values: FormValues = ItemForm.blank();
  protected readonly kindOptions = [
    { value: 'movie' as MediaKind, label: this.t('Film') },
    { value: 'tv' as MediaKind, label: this.t('Série TV') },
  ];

  constructor() {
    // Remet le formulaire à l'état de la fiche à chaque ouverture.
    effect(() => {
      if (!this.open()) return;
      const item = this.item();
      this.kind.set(item?.kind ?? this.initialKind());
      this.values = item ? ItemForm.from(item) : ItemForm.blank();
      this.error.set(null);
    });
  }

  protected save(): void {
    if (this.saving() || !this.values.title.trim()) return;
    const v = this.values;
    const date = (s: string): string | null => (DATE.test(s.trim()) ? s.trim() : null);
    const int = (s: string): number | null => {
      const n = Number.parseInt(String(s ?? '').trim(), 10);
      return Number.isFinite(n) ? n : null;
    };
    const text = (s: string): string | null => String(s ?? '').trim() || null;
    const input: MediaInput = {
      kind: this.kind(),
      title: v.title.trim(),
      originalTitle: text(v.originalTitle),
      tagline: text(v.tagline),
      overview: text(v.overview),
      releaseDate: date(v.releaseDate),
      endDate: date(v.endDate),
      runtime: int(v.runtime),
      seasons: int(v.seasons),
      episodes: int(v.episodes),
      status: text(v.status),
      genres: [...new Set(String(v.genres ?? '').split(',').map((g) => g.trim()).filter((g) => g !== ''))].slice(0, 10),
    };
    const item = this.item();
    this.saving.set(true);
    (item ? this.api.update(item.id, input) : this.api.create(input)).subscribe({
      next: (result) => {
        this.saving.set(false);
        this.saved.emit(result);
      },
      error: (e: unknown) => {
        this.saving.set(false);
        this.error.set(errorMessage(e, this.t('Enregistrement impossible : vérifiez les champs.')));
      },
    });
  }

  private static blank(): FormValues {
    return { title: '', originalTitle: '', tagline: '', overview: '', releaseDate: '', endDate: '', runtime: '', seasons: '', episodes: '', status: '', genres: '' };
  }

  private static from(item: MediaDetail): FormValues {
    const s = (v: string | number | null): string => (v === null ? '' : String(v));
    return {
      title: item.title,
      originalTitle: s(item.originalTitle),
      tagline: s(item.tagline),
      overview: s(item.overview),
      releaseDate: s(item.releaseDate),
      endDate: s(item.endDate),
      runtime: s(item.runtime),
      seasons: s(item.seasons),
      episodes: s(item.episodes),
      status: s(item.status),
      genres: item.genres.join(', '),
    };
  }
}

/** Message d'erreur de l'API ({error} ou violations de validation), sinon le message par défaut. */
export function errorMessage(error: unknown, fallback: string): string {
  const body: unknown = error instanceof HttpErrorResponse ? error.error : null;
  if (typeof body === 'object' && body !== null) {
    const b = body as { error?: unknown; detail?: unknown };
    if (typeof b.error === 'string') return b.error;
    if (typeof b.detail === 'string') return b.detail;
  }
  return fallback;
}
