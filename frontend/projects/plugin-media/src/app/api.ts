import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { i18nKey } from 'icc-sdk';
import { Observable, catchError, of } from 'rxjs';

export const DOMAIN = 'imperium.media';
const API = '/api/ext/imperium.media';

export type MediaKind = 'movie' | 'tv';

export interface MediaStatus {
  readonly tmdbConfigured: boolean;
  readonly canEdit: boolean;
}

export interface MediaSummary {
  readonly id: string;
  readonly kind: MediaKind;
  readonly title: string;
  readonly year: number | null;
  readonly originalTitle: string | null;
  readonly tmdbId: number | null;
  readonly posterUrl: string | null;
  readonly url: string;
  readonly genres?: readonly string[];
  readonly vote?: number | null;
}

export interface MediaList {
  readonly items: readonly MediaSummary[];
  readonly total: number;
  readonly page: number;
  readonly pages: number;
}

export interface CastMember {
  readonly name: string;
  readonly tmdbId: number | null;
  readonly character: string | null;
  readonly profilePath: string | null;
  /** Séries : nombre d'épisodes. */
  readonly episodes?: number | null;
}

export interface CrewMember {
  readonly name: string;
  readonly tmdbId: number | null;
  /** Poste TMDB en anglais (Director, Screenplay…) ; fiches 1.0 : director, writer, novel, creator. */
  readonly job: string;
  readonly department?: string;
  readonly profilePath?: string | null;
  readonly episodes?: number | null;
}

export type ImageType = 'backdrop' | 'poster' | 'logo';

export interface MediaImage {
  readonly id: string;
  readonly type: ImageType;
  readonly status: 'pending' | 'ready' | 'failed';
  readonly language: string | null;
  readonly width: number | null;
  readonly height: number | null;
  readonly thumbUrl: string | null;
  readonly fileUrl: string | null;
}

export interface MediaVideo {
  readonly key: string;
  readonly site: 'YouTube' | 'Vimeo';
  readonly name: string;
  readonly type: string;
  readonly official: boolean;
  readonly language: string | null;
  readonly publishedAt: string | null;
}

export interface MediaFiles {
  readonly images: readonly MediaImage[];
  readonly pending: number;
  readonly videos: readonly MediaVideo[];
}

export interface MediaDetail extends MediaSummary {
  readonly imdbId: string | null;
  readonly tagline: string | null;
  readonly overview: string | null;
  readonly releaseDate: string | null;
  readonly endDate: string | null;
  readonly runtime: number | null;
  readonly seasons: number | null;
  readonly episodes: number | null;
  readonly status: string | null;
  readonly genres: readonly string[];
  readonly countries: readonly string[];
  readonly companies: readonly string[];
  readonly crew: readonly CrewMember[];
  readonly cast: readonly CastMember[];
  readonly vote: number | null;
  readonly backdropUrl: string | null;
  readonly lockedFields: readonly string[];
  readonly createdAt: string;
  readonly updatedAt: string;
  readonly syncedAt: string | null;
}

/** Champs modifiables d'une fiche (PUT /items/{id}, POST /items). */
export interface MediaInput {
  kind: MediaKind;
  title: string;
  originalTitle: string | null;
  tagline: string | null;
  overview: string | null;
  releaseDate: string | null;
  endDate: string | null;
  runtime: number | null;
  seasons: number | null;
  episodes: number | null;
  status: string | null;
  genres: string[];
}

/** Fiche célébrité liée à une personne TMDB (plugin Célébrités, facultatif). */
export interface CelebrityLink {
  readonly id: string;
  readonly name: string;
  readonly url: string;
}

/** Postes résumés en tête de fiche : libellé → postes TMDB (et codes des fiches 1.0). */
export const KEY_JOBS: readonly { readonly label: string; readonly jobs: readonly string[] }[] = [
  { label: i18nKey('Création'), jobs: ['Creator', 'creator'] },
  { label: i18nKey('Réalisation'), jobs: ['Director', 'director'] },
  { label: i18nKey('Scénario'), jobs: ['Screenplay', 'Writer', 'writer'] },
  { label: i18nKey('Œuvre originale'), jobs: ['Novel', 'novel'] },
];

/** Départements TMDB, dans l'ordre d'affichage. */
export const DEPARTMENTS: Readonly<Record<string, string>> = {
  Directing: i18nKey('Réalisation'),
  Writing: i18nKey('Scénario'),
  Production: i18nKey('Production'),
  Camera: i18nKey('Image'),
  Editing: i18nKey('Montage'),
  Sound: i18nKey('Son et musique'),
  Art: i18nKey('Décors'),
  'Costume & Make-Up': i18nKey('Costumes et maquillage'),
  'Visual Effects': i18nKey('Effets visuels'),
  Lighting: i18nKey('Éclairage'),
  Crew: i18nKey('Équipe'),
  Actors: i18nKey('Comédiens'),
};

/** Postes courants traduits ; les autres restent en anglais (libellés TMDB). */
export const JOB_LABELS: Readonly<Record<string, string>> = {
  Creator: i18nKey('Création'),
  creator: i18nKey('Création'),
  Director: i18nKey('Réalisation'),
  director: i18nKey('Réalisation'),
  'Assistant Director': i18nKey('Assistant réalisateur'),
  'First Assistant Director': i18nKey('Premier assistant réalisateur'),
  Screenplay: i18nKey('Scénario'),
  Writer: i18nKey('Scénario'),
  writer: i18nKey('Scénario'),
  Story: i18nKey('Histoire'),
  Novel: i18nKey('Œuvre originale'),
  novel: i18nKey('Œuvre originale'),
  Characters: i18nKey('Personnages'),
  Producer: i18nKey('Production'),
  'Executive Producer': i18nKey('Production exécutive'),
  'Co-Producer': i18nKey('Coproduction'),
  'Associate Producer': i18nKey('Production associée'),
  'Line Producer': i18nKey('Direction de production'),
  Casting: i18nKey('Distribution des rôles'),
  'Director of Photography': i18nKey('Direction de la photographie'),
  Editor: i18nKey('Montage'),
  'Original Music Composer': i18nKey('Musique originale'),
  'Music Supervisor': i18nKey('Supervision musicale'),
  'Production Design': i18nKey('Création des décors'),
  'Art Direction': i18nKey('Direction artistique'),
  'Set Decoration': i18nKey('Décoration de plateau'),
  'Costume Design': i18nKey('Création des costumes'),
  'Makeup Artist': i18nKey('Maquillage'),
  'Visual Effects Supervisor': i18nKey('Supervision des effets visuels'),
  'Sound Designer': i18nKey('Conception sonore'),
  'Stunt Coordinator': i18nKey('Coordination des cascades'),
};

export const IMAGE_TYPES: readonly { readonly type: ImageType; readonly label: string }[] = [
  { type: 'backdrop', label: i18nKey('Images de fond') },
  { type: 'poster', label: i18nKey('Affiches') },
  { type: 'logo', label: i18nKey('Logos') },
];

export const VIDEO_TYPES: Readonly<Record<string, string>> = {
  Trailer: i18nKey('Bande-annonce'),
  Teaser: i18nKey('Teaser'),
  Clip: i18nKey('Extrait'),
  Featurette: i18nKey('Making-of'),
  'Behind the Scenes': i18nKey('Coulisses'),
  Bloopers: i18nKey('Bêtisier'),
  'Opening Credits': i18nKey('Générique'),
};

export const KINDS: Readonly<Record<MediaKind, string>> = {
  movie: i18nKey('Film'),
  tv: i18nKey('Série TV'),
};

/** API du plugin (HttpClient de l'hôte : session, XSRF et redirection 401 inclus). */
@Injectable({ providedIn: 'root' })
export class MediaApi {
  private readonly http = inject(HttpClient);

  status(): Observable<MediaStatus> {
    return this.http.get<MediaStatus>(`${API}/status`);
  }

  list(kind: MediaKind, query: string, page = 1): Observable<MediaList> {
    return this.http.get<MediaList>(`${API}/items`, { params: { kind, q: query, page } });
  }

  item(id: string): Observable<MediaDetail> {
    return this.http.get<MediaDetail>(`${API}/items/${encodeURIComponent(id)}`);
  }

  /** Images TMDB copiées localement (et état de la copie) et vidéos de la fiche. */
  media(id: string): Observable<MediaFiles> {
    return this.http.get<MediaFiles>(`${API}/items/${encodeURIComponent(id)}/media`);
  }

  /** Fiches existantes, indexées « kind:tmdbId ». */
  lookup(works: readonly { kind: MediaKind; tmdbId: number }[]): Observable<Record<string, MediaSummary>> {
    if (works.length === 0) return of({});
    return this.http.get<Record<string, MediaSummary>>(`${API}/lookup`, { params: { works: works.map((w) => `${w.kind}:${w.tmdbId}`).join(',') } });
  }

  import(kind: MediaKind, tmdbId: number): Observable<MediaDetail> {
    return this.http.post<MediaDetail>(`${API}/items/import`, { kind, tmdbId });
  }

  create(input: MediaInput): Observable<MediaDetail> {
    return this.http.post<MediaDetail>(`${API}/items`, input);
  }

  update(id: string, input: MediaInput): Observable<MediaDetail> {
    return this.http.put<MediaDetail>(`${API}/items/${encodeURIComponent(id)}`, input);
  }

  refresh(id: string, reset = false): Observable<MediaDetail> {
    return this.http.post<MediaDetail>(`${API}/items/${encodeURIComponent(id)}/refresh`, null, { params: reset ? { reset: 1 } : {} });
  }

  remove(id: string): Observable<unknown> {
    return this.http.delete(`${API}/items/${encodeURIComponent(id)}`);
  }

  /** Fiches du plugin Célébrités pour des personnes TMDB ; vide si le plugin est absent ou le droit manquant. */
  celebrities(tmdbIds: readonly number[]): Observable<Record<string, CelebrityLink>> {
    if (tmdbIds.length === 0) return of({});
    return this.http
      .get<Record<string, CelebrityLink>>('/api/ext/imperium.celebrities/celebrities/by-tmdb', { params: { ids: tmdbIds.slice(0, 200).join(',') } })
      .pipe(catchError(() => of({})));
  }
}
