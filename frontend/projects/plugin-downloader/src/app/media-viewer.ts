import {
  ChangeDetectionStrategy, Component, ElementRef, afterNextRender, computed, inject, input, model, output, viewChild,
} from '@angular/core';
import { UiButton } from 'ic-angular-uikit';
import { I18n, TranslatePipe } from 'icc-sdk';
import { MediaFile, fileUrl } from './api';
import { formatBytes } from './format';

/** Élément affiché : fichier de la bibliothèque ou aperçu d'une publication d'un compte parcouru. */
export interface ViewerItem {
  readonly id: string;
  readonly name: string;
  readonly kind: string;
  readonly src: string;
  /** Lien de téléchargement du fichier (bibliothèque) ; null pour un aperçu. */
  readonly download: string | null;
  readonly size: number | null;
  /** Publication d'origine, ouverte dans un nouvel onglet. */
  readonly link: string | null;
}

/** Fichiers d'un téléchargement terminé → éléments de la visionneuse. */
export function fileItems(files: readonly MediaFile[]): ViewerItem[] {
  return files.map((f) => ({ id: f.id, name: f.name, kind: f.kind, src: fileUrl(f, true), download: fileUrl(f), size: f.size, link: null }));
}

/** Distance horizontale minimale (px) d'un glissé tactile pour passer au média voisin. */
const SWIPE = 50;

/**
 * Visionneuse occupant toute la fenêtre (dialogue natif modal, couche supérieure) : un média à la fois,
 * navigation précédent / suivant (boutons, flèches du clavier, glissé tactile), Échap ou clic hors du média pour fermer.
 */
@Component({
  selector: 'dl-media-viewer',
  imports: [TranslatePipe, UiButton],
  changeDetection: ChangeDetectionStrategy.OnPush,
  // Écoutés sur l'hôte : les évènements du dialogue (couche supérieure) remontent quand même dans le DOM.
  // Le clic hors du média n'est qu'un raccourci souris : Échap et le bouton Fermer restent la voie accessible.
  host: {
    '(keydown)': 'onKey($event)',
    '(click)': 'onClick($event)',
    '(touchstart)': 'onTouchStart($event)',
    '(touchend)': 'onTouchEnd($event)',
  },
  template: `
    @let f = file();
    <dialog #dialog class="viewer" [attr.aria-label]="f.name" (close)="closed.emit()">
      <header class="bar">
        <span class="name" [title]="f.name">{{ f.name }}</span>
        <span class="info">
          @if (items().length > 1) { {{ '{current} sur {total}' | t: { current: index() + 1, total: items().length } }} }
          @if (items().length > 1 && f.size !== null) { · }
          @if (f.size !== null) { {{ size(f.size) }} }
        </span>
        @if (f.link) {
          <a uiButton variant="ghost" size="sm" icon="fa:arrow-up-right-from-square" [href]="f.link" target="_blank" rel="noopener noreferrer nofollow"
             [attr.aria-label]="'Voir la publication' | t"></a>
        }
        @if (f.download) {
          <a uiButton variant="ghost" size="sm" icon="fa:download" [href]="f.download" [attr.download]="f.name"
             [attr.aria-label]="'Télécharger {name}' | t: { name: f.name }"></a>
        }
        <button uiButton variant="ghost" size="sm" icon="fa:xmark" autofocus (click)="close()"
                [attr.aria-label]="'Fermer la visionneuse' | t"></button>
      </header>

      <div class="stage">
        @switch (f.kind) {
          @case ('image') { <img [src]="f.src" [alt]="f.name" decoding="async" /> }
          @case ('video') { <video [src]="f.src" controls autoplay playsinline [attr.aria-label]="f.name"></video> }
          @case ('audio') { <audio [src]="f.src" controls autoplay [attr.aria-label]="f.name"></audio> }
        }
      </div>

      @if (items().length > 1) {
        <button uiButton variant="ghost" icon="dl:chevron-left" class="nav prev" [disabled]="index() === 0" (click)="go(-1)"
                [attr.aria-label]="'Média précédent' | t"></button>
        <button uiButton variant="ghost" icon="dl:chevron-right" class="nav next" [disabled]="index() === items().length - 1"
                (click)="go(1)" [attr.aria-label]="'Média suivant' | t"></button>
      }
    </dialog>
  `,
  styles: `
    .viewer {
      position: fixed; inset: 0; inline-size: 100vw; block-size: 100dvh; max-inline-size: none; max-block-size: none;
      margin: 0; padding: 0; border: 0; background: #000; color: #fff; overscroll-behavior: contain;
    }
    .viewer[open] { display: grid; grid-template-rows: auto minmax(0, 1fr); }
    .viewer::backdrop { background: rgb(0 0 0 / .6); }
    .bar { display: flex; align-items: center; gap: .5rem; padding: .5rem .75rem; background: rgb(0 0 0 / .5); min-inline-size: 0; }
    .name { flex: 1; min-inline-size: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .9rem; }
    .info { color: rgb(255 255 255 / .7); font-size: .8rem; white-space: nowrap; }
    .stage { display: flex; align-items: center; justify-content: center; min-block-size: 0; padding: .5rem; }
    /* Agrandi ou réduit pour occuper tout l’espace disponible, proportions conservées. */
    .stage img, .stage video { inline-size: 100%; block-size: 100%; object-fit: contain; }
    .stage audio { inline-size: min(100%, 36rem); }
    .nav { position: absolute; inset-block-start: 50%; translate: 0 -50%; background: rgb(0 0 0 / .45); border-radius: 999px; }
    .prev { inset-inline-start: .5rem; }
    .next { inset-inline-end: .5rem; }
  `,
})
export class MediaViewer {
  private readonly i18n = inject(I18n);
  private readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  private touchX: number | null = null;

  readonly items = input.required<readonly ViewerItem[]>();
  readonly index = model(0);
  readonly closed = output();

  protected readonly file = computed(() => this.items()[Math.min(this.index(), this.items().length - 1)]);

  constructor() {
    afterNextRender(() => this.dialog().nativeElement.showModal());
  }

  close(): void {
    this.dialog().nativeElement.close();
  }

  protected go(step: number): void {
    const next = this.index() + step;
    if (next >= 0 && next < this.items().length) {
      this.index.set(next);
    }
  }

  protected onKey(event: KeyboardEvent): void {
    // Les flèches restent aux contrôles de la vidéo / du son quand ils ont le focus (avance, volume).
    if (event.target instanceof HTMLMediaElement) {
      return;
    }
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      event.preventDefault();
      this.go(event.key === 'ArrowLeft' ? -1 : 1);
    }
  }

  protected onClick(event: MouseEvent): void {
    if (event.target instanceof Element && event.target.classList.contains('stage')) {
      this.close();
    }
  }

  protected onTouchStart(event: TouchEvent): void {
    this.touchX = event.touches.length === 1 ? event.touches[0].clientX : null;
  }

  protected onTouchEnd(event: TouchEvent): void {
    if (this.touchX === null || event.changedTouches.length === 0) {
      return;
    }
    const dx = event.changedTouches[0].clientX - this.touchX;
    this.touchX = null;
    if (Math.abs(dx) >= SWIPE) {
      this.go(dx < 0 ? 1 : -1);
    }
  }

  protected size(bytes: number): string {
    return formatBytes(bytes, this.i18n.locale());
  }
}
