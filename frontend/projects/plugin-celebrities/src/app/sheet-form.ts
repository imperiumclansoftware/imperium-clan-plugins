import { ChangeDetectionStrategy, Component, effect, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { UiAlert, UiButton, UiDialog, UiDialogFooter, UiSelect, UiTextField, UiTextarea } from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { DOMAIN, GENDERS, Gender, PLATFORMS, Sheet, SheetInput, SheetsApi, Social, apiError } from './api';

interface SocialRow {
  platform: string;
  handle: string;
  url: string;
  source?: string;
}

/** Valeurs du formulaire (texte ; conversion à l'envoi). */
interface FormValues {
  name: string;
  birthName: string;
  alsoKnownAs: string;
  biography: string;
  birthDate: string;
  deathDate: string;
  birthPlace: string;
  gender: Gender | '';
  nationalities: string;
  occupations: string;
  heightCm: string;
  netWorthUsd: string;
  website: string;
  tmdbId: string;
  wikidataId: string;
  imdbId: string;
}

const SOCIAL_URLS: Readonly<Record<string, string>> = {
  instagram: 'https://www.instagram.com/%s/',
  x: 'https://x.com/%s',
  facebook: 'https://www.facebook.com/%s',
  tiktok: 'https://www.tiktok.com/@%s',
  youtube: 'https://www.youtube.com/@%s',
  threads: 'https://www.threads.net/@%s',
  bluesky: 'https://bsky.app/profile/%s',
  linkedin: 'https://www.linkedin.com/in/%s/',
  twitch: 'https://www.twitch.tv/%s',
  snapchat: 'https://www.snapchat.com/add/%s',
};

/** Dialogue de modification d'une fiche : les champs changés sont verrouillés côté serveur. */
@Component({
  selector: 'celeb-sheet-form',
  imports: [FormsModule, TranslatePipe, UiAlert, UiButton, UiDialog, UiDialogFooter, UiSelect, UiTextField, UiTextarea],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ui-dialog [title]="'Modifier la fiche' | t" size="lg" [open]="open()" (closed)="closed.emit()">
      @if (open()) {
        <form class="form" (ngSubmit)="save()">
          <div class="row">
            <ui-text-field name="name" [label]="'Nom' | t" required [maxLength]="200" [(ngModel)]="v.name" />
            <ui-text-field name="birthName" [label]="'Nom de naissance' | t" [maxLength]="200" [(ngModel)]="v.birthName" />
          </div>
          <ui-text-field name="alsoKnownAs" [label]="'Autres noms' | t" [hint]="'Séparés par des virgules.' | t" [(ngModel)]="v.alsoKnownAs" />
          <ui-textarea name="biography" [label]="'Biographie' | t" [rows]="6" [maxLength]="8000" [(ngModel)]="v.biography" />
          <div class="row">
            <ui-text-field name="birthDate" [label]="'Naissance' | t" placeholder="AAAA-MM-JJ" [(ngModel)]="v.birthDate" />
            <ui-text-field name="deathDate" [label]="'Décès' | t" placeholder="AAAA-MM-JJ" [(ngModel)]="v.deathDate" />
            <ui-text-field name="birthPlace" [label]="'Lieu de naissance' | t" [maxLength]="200" [(ngModel)]="v.birthPlace" />
          </div>
          <div class="row">
            <ui-select name="gender" [label]="'Genre' | t" [options]="genderOptions" [(ngModel)]="v.gender" />
            <ui-text-field name="heightCm" type="number" [label]="'Taille (cm)' | t" [(ngModel)]="v.heightCm" />
            <ui-text-field name="netWorthUsd" type="number" [label]="'Fortune estimée (USD)' | t" [(ngModel)]="v.netWorthUsd" />
          </div>
          <div class="row">
            <ui-text-field name="nationalities" [label]="'Nationalités' | t" [hint]="'Séparées par des virgules.' | t" [(ngModel)]="v.nationalities" />
            <ui-text-field name="occupations" [label]="'Métiers' | t" [hint]="'Séparés par des virgules.' | t" [(ngModel)]="v.occupations" />
          </div>
          <ui-text-field name="website" type="url" [label]="'Site officiel' | t" [(ngModel)]="v.website" />

          <fieldset class="socials">
            <legend>{{ 'Réseaux sociaux' | t }}</legend>
            @for (row of socials(); track $index; let i = $index) {
              <div class="social">
                <ui-select [name]="'platform' + i" [ariaLabel]="'Réseau' | t" [options]="platformOptions" [(ngModel)]="row.platform" (ngModelChange)="fillUrl(row)" />
                <ui-text-field [name]="'handle' + i" [ariaLabel]="'Identifiant' | t" placeholder="identifiant" [(ngModel)]="row.handle" (ngModelChange)="fillUrl(row)" />
                <ui-text-field [name]="'url' + i" type="url" [ariaLabel]="'Adresse' | t" placeholder="https://…" [(ngModel)]="row.url" />
                <button uiButton type="button" variant="ghost" size="sm" icon="lucide:trash-2" [attr.aria-label]="'Retirer' | t" (click)="removeSocial(i)"></button>
              </div>
            }
            @if (socials().length < 20) {
              <button uiButton type="button" variant="outline" size="sm" icon="lucide:plus" (click)="addSocial()">{{ 'Ajouter un réseau' | t }}</button>
            }
          </fieldset>

          <details>
            <summary>{{ 'Identifiants des sources' | t }}</summary>
            <div class="row">
              <ui-text-field name="tmdbId" type="number" [label]="'Identifiant TMDB' | t" [(ngModel)]="v.tmdbId" />
              <ui-text-field name="wikidataId" [label]="'Élément Wikidata' | t" placeholder="Q123" [(ngModel)]="v.wikidataId" />
              <ui-text-field name="imdbId" [label]="'Identifiant IMDb' | t" placeholder="nm0000123" [(ngModel)]="v.imdbId" />
            </div>
          </details>
          <p class="hint">{{ 'Les champs modifiés ne seront plus remplacés lors des actualisations depuis les sources.' | t }}</p>
          @if (error(); as e) {
            <ui-alert tone="danger">{{ e }}</ui-alert>
          }
        </form>
      }
      <footer uiDialogFooter>
        <button uiButton variant="ghost" (click)="closed.emit()">{{ 'Annuler' | t }}</button>
        <button uiButton icon="lucide:save" [loading]="saving()" [disabled]="saving() || !v.name.trim()" (click)="save()">{{ 'Enregistrer' | t }}</button>
      </footer>
    </ui-dialog>
  `,
  styles: `
    .form { display: grid; gap: .75rem; }
    .row { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); }
    .socials { display: grid; gap: .5rem; border: 1px solid var(--ui-color-border, #444); border-radius: .5rem; padding: .75rem; }
    .social { display: grid; gap: .5rem; grid-template-columns: 9rem 1fr 1.5fr auto; align-items: end; }
    @media (max-width: 40rem) { .social { grid-template-columns: 1fr 1fr; } }
    .hint { margin: 0; font-size: .85rem; color: var(--ui-color-text-muted); }
    summary { cursor: pointer; margin-block-end: .5rem; }
  `,
})
export class SheetForm {
  private readonly api = inject(SheetsApi);
  private readonly t = inject(I18n).scope(DOMAIN);

  readonly open = input(false);
  readonly sheet = input.required<Sheet>();
  readonly saved = output<Sheet>();
  readonly closed = output();

  protected v: FormValues = SheetForm.from(null);
  protected readonly socials = signal<SocialRow[]>([]);
  protected readonly saving = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly genderOptions = [
    { value: '' as Gender | '', label: this.t('Non renseigné') },
    ...(Object.keys(GENDERS) as Gender[]).map((g) => ({ value: g as Gender | '', label: this.t(GENDERS[g]) })),
  ];
  protected readonly platformOptions = Object.entries(PLATFORMS).map(([value, label]) => ({ value, label: this.t(label) }));

  constructor() {
    effect(() => {
      if (!this.open()) return;
      const sheet = this.sheet();
      this.v = SheetForm.from(sheet);
      this.socials.set(sheet.socials.map((s) => ({ ...s })));
      this.error.set(null);
    });
  }

  protected addSocial(): void {
    this.socials.update((rows) => [...rows, { platform: 'instagram', handle: '', url: '' }]);
  }

  protected removeSocial(index: number): void {
    this.socials.update((rows) => rows.filter((_, i) => i !== index));
  }

  /** Adresse proposée d'après le réseau et l'identifiant. */
  protected fillUrl(row: SocialRow): void {
    const pattern = SOCIAL_URLS[row.platform];
    const handle = String(row.handle ?? '').trim().replace(/^@/, '');
    if (pattern && handle && /^[\p{L}\p{N}._-]{1,100}$/u.test(handle)) {
      row.url = pattern.replace('%s', encodeURIComponent(handle));
    }
  }

  protected save(): void {
    if (this.saving() || !this.v.name.trim()) return;
    const v = this.v;
    const text = (s: string): string | null => String(s ?? '').trim() || null;
    const list = (s: string): string[] => [...new Set(String(s ?? '').split(',').map((x) => x.trim()).filter((x) => x !== ''))];
    const int = (s: string): number | null => {
      const n = Number.parseInt(String(s ?? '').trim(), 10);
      return Number.isFinite(n) ? n : null;
    };
    const socials: Social[] = this.socials()
      .map((r) => ({ platform: r.platform, handle: String(r.handle ?? '').trim().replace(/^@/, ''), url: String(r.url ?? '').trim(), source: r.source }))
      .filter((r) => r.handle !== '' && r.url !== '');
    const input: SheetInput = {
      name: v.name.trim(),
      birthName: text(v.birthName),
      alsoKnownAs: list(v.alsoKnownAs).slice(0, 10),
      biography: text(v.biography),
      birthDate: text(v.birthDate),
      deathDate: text(v.deathDate),
      birthPlace: text(v.birthPlace),
      gender: v.gender === '' ? null : v.gender,
      nationalities: list(v.nationalities).slice(0, 6),
      occupations: list(v.occupations).slice(0, 12),
      heightCm: int(v.heightCm),
      netWorthUsd: int(v.netWorthUsd),
      website: text(v.website),
      socials,
      tmdbId: int(v.tmdbId),
      wikidataId: text(v.wikidataId)?.toUpperCase() ?? null,
      imdbId: text(v.imdbId),
    };
    this.saving.set(true);
    this.api.update(this.sheet().id, input).subscribe({
      next: (sheet) => {
        this.saving.set(false);
        this.saved.emit(sheet);
      },
      error: (e: unknown) => {
        this.saving.set(false);
        this.error.set(apiError(e, this.t('Enregistrement impossible : vérifiez les champs.')));
      },
    });
  }

  private static from(sheet: Sheet | null): FormValues {
    const s = (value: string | number | null | undefined): string => (value === null || value === undefined ? '' : String(value));
    return {
      name: sheet?.name ?? '',
      birthName: s(sheet?.birthName),
      alsoKnownAs: (sheet?.alsoKnownAs ?? []).join(', '),
      biography: s(sheet?.biography),
      birthDate: s(sheet?.birthDate),
      deathDate: s(sheet?.deathDate),
      birthPlace: s(sheet?.birthPlace),
      gender: sheet?.gender ?? '',
      nationalities: (sheet?.nationalities ?? []).join(', '),
      occupations: (sheet?.occupations ?? []).join(', '),
      heightCm: s(sheet?.heightCm),
      netWorthUsd: s(sheet?.netWorthUsd),
      website: s(sheet?.website),
      tmdbId: s(sheet?.tmdbId),
      wikidataId: s(sheet?.wikidataId),
      imdbId: s(sheet?.imdbId),
    };
  }
}
