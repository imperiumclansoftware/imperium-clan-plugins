import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { Router } from '@angular/router';
import { UiAlert, UiButton, UiDialog, UiDialogFooter, UiFileEntry, UiFileManager, UiFileManagerError, fileFamily } from 'ic-angular-uikit';
import { TranslatePipe } from 'icc-sdk';
import { FolderRights, NO_RIGHTS, filesSource, sameRights } from './files-api';

/**
 * Gestionnaire de fichiers : espace partagé et dossiers publiés par les autres plugins (galeries des célébrités,
 * images des fiches Médias…). Le dossier ouvert est gardé dans l'adresse (?dossier=…).
 */
@Component({
  selector: 'files-page',
  imports: [TranslatePipe, UiAlert, UiButton, UiDialog, UiDialogFooter, UiFileManager],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <header class="head">
      <h1>{{ 'Fichiers' | t }}</h1>
      <p class="muted">{{ 'Espace partagé et fichiers des autres plugins : les actions proposées dépendent du dossier et de vos droits.' | t }}</p>
    </header>

    @if (error(); as message) {
      <ui-alert tone="danger" [dismissible]="true" (dismissed)="error.set(null)">{{ message }}</ui-alert>
    }

    <ui-file-manager class="manager" [source]="source()" [(folder)]="folder" [accept]="accept()" maxFileSize="25 Mo"
                     selectionMode="multiple" [ariaLabel]="'Fichiers' | t" (open)="openFile($event)" (failed)="failed($event)" />

    <ui-dialog [title]="preview()?.name ?? ''" size="lg" [open]="preview() !== null" (closed)="preview.set(null)">
      @if (preview(); as file) {
        <figure class="preview">
          @switch (family(file)) {
            @case ('image') { <img [src]="file.url" [alt]="file.name" /> }
            @case ('video') { <video [src]="file.url" controls preload="metadata"></video> }
            @case ('audio') { <audio [src]="file.url" controls preload="metadata"></audio> }
          }
        </figure>
      }
      <div uiDialogFooter class="actions">
        @if (preview()?.url; as url) {
          <a uiButton variant="ghost" icon="lucide:download" [href]="url + (url.includes('?') ? '&' : '?') + 'download=1'" download>{{ 'Télécharger' | t }}</a>
        }
        <button uiButton (click)="preview.set(null)">{{ 'Fermer' | t }}</button>
      </div>
    </ui-dialog>
  `,
  styles: `
    :host { display: block; }
    .head { margin-block-end: 1rem; }
    .head h1 { margin: 0 0 .25rem; }
    .muted { color: var(--ui-color-text-muted); margin: 0; }
    .manager { --ui-file-manager-height: calc(100dvh - 16rem); display: block; margin-block-start: 1rem; }
    .preview { margin: 0; display: grid; justify-items: center; }
    .preview img, .preview video { max-inline-size: 100%; max-block-size: 70vh; object-fit: contain; border-radius: .5rem; }
    .preview audio { inline-size: 100%; }
    .actions { display: flex; gap: .5rem; justify-content: flex-end; }
  `,
})
export class FilesPage {
  private readonly http = inject(HttpClient);
  private readonly router = inject(Router);

  /** Dossier demandé dans l'adresse. */
  readonly dossier = input<string | undefined>(undefined);

  protected readonly folder = signal<string | null>(null);
  protected readonly rights = signal<FolderRights>(NO_RIGHTS, { equal: sameRights });
  protected readonly accept = signal('');
  protected readonly preview = signal<UiFileEntry | null>(null);
  protected readonly error = signal<string | null>(null);

  protected readonly source = computed(() =>
    filesSource(this.http, this.rights(), (rights, accept) => {
      this.rights.set(rights);
      this.accept.set(accept);
    }),
  );

  constructor() {
    effect(() => {
      const wanted = this.dossier() ?? null;
      untracked(() => {
        if (wanted !== this.folder()) this.folder.set(wanted);
      });
    });
    effect(() => {
      const folder = this.folder();
      untracked(() => {
        if (folder !== (this.dossier() ?? null)) {
          void this.router.navigate([], { queryParams: { dossier: folder }, replaceUrl: true });
        }
        this.error.set(null);
      });
    });
  }

  protected family(entry: UiFileEntry): string {
    return fileFamily(entry);
  }

  /** Image, vidéo ou son : aperçu ; autre type : ouvert dans un nouvel onglet (ou téléchargé par le navigateur). */
  protected openFile(entry: UiFileEntry): void {
    if (!entry.url) return;
    if (['image', 'video', 'audio'].includes(fileFamily(entry))) {
      this.preview.set(entry);
    } else {
      window.open(entry.url, '_blank', 'noopener');
    }
  }

  protected failed(event: UiFileManagerError): void {
    this.error.set(event.message);
  }
}
