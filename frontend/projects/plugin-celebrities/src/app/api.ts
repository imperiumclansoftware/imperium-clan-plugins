import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { i18nKey } from 'icc-sdk';
import { Observable, of } from 'rxjs';
import { assetUrl } from './asset';

export const DOMAIN = 'imperium.celebrities';
const API = '/api/ext/imperium.celebrities';

export interface Celebrity {
  readonly id: number;
  readonly name: string;
  readonly profilePath: string | null;
  /** Métier principal selon TMDB (Acting, Directing…). */
  readonly department: string;
  readonly knownFor: readonly string[];
  readonly followed: boolean;
}

export interface CelebrityPage {
  readonly page: number;
  readonly totalPages: number;
  readonly results: readonly Celebrity[];
}

export interface Credit {
  readonly id: number;
  readonly mediaType: 'movie' | 'tv';
  readonly title: string;
  readonly roles: readonly string[];
  readonly date: string | null;
  readonly posterPath: string | null;
  readonly vote: number | null;
  readonly votes: number;
}

export interface CelebrityDetail extends Celebrity {
  readonly biography: string;
  readonly birthday: string | null;
  readonly deathday: string | null;
  readonly placeOfBirth: string;
  readonly alsoKnownAs: readonly string[];
  readonly imdbId: string | null;
  readonly photos: readonly string[];
  readonly credits: readonly Credit[];
  readonly creditCount: number;
}

/** Métiers renvoyés par TMDB (anglais) → libellés sources du plugin. */
export const DEPARTMENTS: Readonly<Record<string, string>> = {
  Acting: i18nKey('Interprétation'),
  Directing: i18nKey('Réalisation'),
  Writing: i18nKey('Scénario'),
  Production: i18nKey('Production'),
  Sound: i18nKey('Musique et son'),
  Camera: i18nKey('Image'),
  Editing: i18nKey('Montage'),
  Art: i18nKey('Décors'),
  'Costume & Make-Up': i18nKey('Costumes et maquillage'),
  'Visual Effects': i18nKey('Effets visuels'),
  Lighting: i18nKey('Éclairage'),
  Crew: i18nKey('Équipe technique'),
  Creator: i18nKey('Création'),
};

export type Gender = 'female' | 'male' | 'nonbinary' | 'other';
export type SourceName = 'tmdb' | 'wikipedia' | 'ninjas';
export type ImageSource = 'tmdb' | 'wikimedia' | 'openverse' | 'immich' | 'downloader' | 'upload';

export interface SheetStatus {
  readonly canEdit: boolean;
  readonly sources: Readonly<Record<SourceName, boolean>>;
  readonly gallery: { readonly wikimedia: boolean; readonly openverse?: boolean; readonly immich: boolean; readonly downloader: boolean; readonly duplicates?: boolean };
  /** Médias actif et consultable par le membre. */
  readonly media: boolean;
  readonly mediaEdit: boolean;
}

export interface SheetSummary {
  readonly id: string;
  readonly name: string;
  readonly portraitUrl: string | null;
  readonly department: string | null;
  readonly occupations: readonly string[];
  readonly birthDate: string | null;
  readonly deathDate: string | null;
  readonly tmdbId: number | null;
  readonly url: string;
}

export interface SheetList {
  readonly items: readonly SheetSummary[];
  readonly total: number;
  readonly page: number;
  readonly pages: number;
}

export interface Social {
  readonly platform: string;
  readonly handle: string;
  readonly url: string;
  readonly source?: string;
}

export interface SourceState {
  readonly status: 'ok' | 'error' | 'missing';
  readonly at: string;
  readonly message?: string;
}

/** Fiche créée depuis TMDB ou Wikidata : `mediaQueued` si les fiches Médias de la filmographie sont créées en tâche de fond. */
export interface ImportedSheet extends Sheet {
  readonly mediaQueued?: boolean;
}

/** Résultat de « Importer tout l'album » : photos ajoutées, recopiées (modifiées dans Immich ou en échec), à jour, refusées (galerie pleine). */
/** Import de l'album Immich mis en file : le worker crée les images, la galerie les montre au fil des copies. */
export interface ImmichAlbumImport {
  readonly queued: boolean;
}

export interface Sheet extends SheetSummary {
  readonly portraitFullUrl: string | null;
  readonly birthName: string | null;
  readonly alsoKnownAs: readonly string[];
  readonly biography: string | null;
  readonly biographySource: 'tmdb' | 'wikipedia' | 'manual' | null;
  readonly birthPlace: string | null;
  readonly gender: Gender | null;
  readonly nationalities: readonly string[];
  readonly heightCm: number | null;
  readonly netWorthUsd: number | null;
  readonly website: string | null;
  readonly socials: readonly Social[];
  readonly wikidataId: string | null;
  readonly imdbId: string | null;
  readonly wikipediaUrl: string | null;
  readonly commonsCategory: string | null;
  /** Album Immich rattaché (présélectionné à l'import, importé en entier par « Importer tout l'album »). */
  readonly immichAlbumId: string | null;
  readonly lockedFields: readonly string[];
  readonly sources: Readonly<Partial<Record<SourceName, SourceState>>>;
  readonly imageCount: number;
  readonly createdAt: string;
  readonly updatedAt: string;
  readonly syncedAt: string | null;
}

export interface SheetInput {
  name: string;
  birthName: string | null;
  alsoKnownAs: string[];
  biography: string | null;
  birthDate: string | null;
  deathDate: string | null;
  birthPlace: string | null;
  gender: Gender | null;
  nationalities: string[];
  occupations: string[];
  heightCm: number | null;
  netWorthUsd: number | null;
  website: string | null;
  socials: Social[];
  tmdbId: number | null;
  wikidataId: string | null;
  imdbId: string | null;
}

export interface MediaLink {
  readonly id: string;
  readonly kind: 'movie' | 'tv';
  readonly title: string;
  readonly year: number | null;
  readonly posterUrl: string | null;
  readonly url: string;
}

export interface SheetCredit {
  readonly id: string;
  readonly source: 'tmdb' | 'manual';
  readonly kind: 'movie' | 'tv';
  readonly title: string;
  readonly tmdbId: number | null;
  readonly date: string | null;
  readonly roles: readonly string[];
  readonly posterPath: string | null;
  readonly vote: number | null;
  readonly votes: number;
  readonly media: MediaLink | null;
}

export interface GalleryImage {
  readonly id: string;
  readonly status: 'pending' | 'ready' | 'failed';
  readonly source: ImageSource;
  readonly sourceUrl: string | null;
  readonly author: string | null;
  readonly license: string | null;
  readonly licenseUrl: string | null;
  readonly caption: string | null;
  readonly width: number | null;
  readonly height: number | null;
  readonly size: number | null;
  readonly error: string | null;
  readonly portrait: boolean;
  readonly thumbUrl: string | null;
  readonly fileUrl: string | null;
  readonly createdAt: string;
}

/** Doublons d'une galerie : même photo (empreinte visuelle proche) et copies refusées car déjà présentes. */
export interface DuplicateScan {
  readonly groups: readonly { readonly keep: GalleryImage; readonly remove: readonly GalleryImage[] }[];
  readonly failed: readonly GalleryImage[];
  /** Images pas encore analysées : rappeler `duplicates()` jusqu'à 0. */
  readonly pending: number;
}

export interface GalleryPage {
  readonly items: readonly GalleryImage[];
  readonly total: number;
  readonly page: number;
  readonly pages: number;
}

/** Image proposée par une source, avant import. */
export interface Candidate {
  readonly ref: string;
  readonly thumbUrl: string;
  readonly label?: string | null;
  readonly detail?: string | null;
}

export interface TmdbCandidates {
  readonly items: readonly { ref: string; width: number | null; height: number | null }[];
  readonly imported?: readonly string[];
}

export interface DownloadCandidates {
  readonly items: readonly { ref: string; name: string; platform: string; author: string | null; title: string | null; url: string; createdAt: string }[];
  readonly nextOffset: number | null;
  readonly imported: readonly string[];
  readonly accounts: readonly Social[];
}

/** Photo trouvée par Openverse (plugin imperium.openverse). */
export interface OpenverseImage {
  readonly id: string;
  readonly title: string | null;
  readonly creator: string | null;
  readonly license: string;
  readonly provider: string | null;
  readonly width: number | null;
  readonly height: number | null;
}

export interface CommonsFile {
  readonly file: string;
  readonly width: number | null;
  readonly height: number | null;
  readonly author: string | null;
  readonly license: string | null;
  readonly description: string | null;
}

export interface WikiSearchResult {
  readonly title: string;
  readonly description: string | null;
  readonly wikidataId: string | null;
  readonly image: string | null;
}

export interface ImmichAlbum {
  readonly id: string;
  readonly name: string;
  readonly assetCount: number;
  readonly thumbnailAssetId: string | null;
}

/** Fiche citée par l'import depuis les albums Immich. */
export interface AlbumSheet {
  readonly id: string;
  readonly name: string;
  readonly url: string;
}

/** Album Immich vu par l'import : nom de personne déduit, fiche déjà rattachée ou fiche existante du même nom. */
export interface AlbumEntry {
  readonly id: string;
  readonly name: string;
  readonly assetCount: number;
  readonly thumbnailAssetId: string | null;
  readonly personName: string | null;
  readonly celebrity: AlbumSheet | null;
  readonly existing: AlbumSheet | null;
}

export interface AlbumList {
  readonly items: readonly AlbumEntry[];
  /** TMDB configuré (recherche des personnes possible). */
  readonly tmdb: boolean;
  /** Les fiches Médias de la filmographie seront créées aussi. */
  readonly media: boolean;
}

/** Personne TMDB proposée pour un album : `exact` si le nom correspond, `sheet` si une fiche existe déjà. */
export interface AlbumCandidate extends Omit<Celebrity, 'followed'> {
  readonly exact: boolean;
  readonly sheet: { readonly id: string; readonly name: string; readonly hasAlbum: boolean } | null;
}

export interface AlbumMatch {
  readonly match: number | null;
  readonly ambiguous: boolean;
  readonly candidates: readonly AlbumCandidate[];
}

export type AlbumTarget = { readonly albumId: string; readonly tmdbId: number } | { readonly albumId: string; readonly celebrityId: string };

export interface ImmichPerson {
  readonly id: string;
  readonly name: string | null;
}

export interface ImmichAsset {
  readonly id: string;
  readonly fileName: string;
  readonly takenAt: string | null;
}

export const GENDERS: Readonly<Record<Gender, string>> = {
  female: i18nKey('Femme'),
  male: i18nKey('Homme'),
  nonbinary: i18nKey('Non binaire'),
  other: i18nKey('Autre'),
};

export const SOURCE_LABELS: Readonly<Record<SourceName, string>> = {
  tmdb: 'TMDB',
  wikipedia: 'Wikidata / Wikipédia',
  ninjas: 'API Ninjas',
};

export const IMAGE_SOURCES: Readonly<Record<ImageSource, string>> = {
  tmdb: 'TMDB',
  wikimedia: 'Wikimedia Commons',
  immich: 'Immich',
  downloader: i18nKey('Téléchargements'),
  upload: i18nKey('Envoi'),
  openverse: 'Openverse',
};

export const PLATFORMS: Readonly<Record<string, string>> = {
  instagram: 'Instagram',
  x: 'X (Twitter)',
  facebook: 'Facebook',
  tiktok: 'TikTok',
  youtube: 'YouTube',
  threads: 'Threads',
  bluesky: 'Bluesky',
  linkedin: 'LinkedIn',
  twitch: 'Twitch',
  snapchat: 'Snapchat',
  other: i18nKey('Autre'),
};

const WIKI = '/api/ext/imperium.wikipedia';
const IMMICH = '/api/ext/imperium.immich';
const OPENVERSE = '/api/ext/imperium.openverse';

/** Fiches locales, galeries et filmographies (API /celebrities et /images du plugin). */
@Injectable({ providedIn: 'root' })
export class SheetsApi {
  private readonly http = inject(HttpClient);

  status(): Observable<SheetStatus> {
    return this.http.get<SheetStatus>(`${API}/celebrities/status`);
  }

  list(query: string, page = 1): Observable<SheetList> {
    return this.http.get<SheetList>(`${API}/celebrities`, { params: { q: query, page } });
  }

  byTmdb(ids: readonly number[]): Observable<Record<string, { id: string; name: string; url: string }>> {
    if (ids.length === 0) return of({});
    return this.http.get<Record<string, { id: string; name: string; url: string }>>(`${API}/celebrities/by-tmdb`, { params: { ids: ids.join(',') } });
  }

  get(id: string): Observable<Sheet> {
    return this.http.get<Sheet>(`${API}/celebrities/${encodeURIComponent(id)}`);
  }

  import(source: { tmdbId: number } | { wikidataId: string }): Observable<ImportedSheet> {
    return this.http.post<ImportedSheet>(`${API}/celebrities/import`, source);
  }

  create(input: SheetInput): Observable<Sheet> {
    return this.http.post<Sheet>(`${API}/celebrities`, input);
  }

  update(id: string, input: SheetInput): Observable<Sheet> {
    return this.http.put<Sheet>(`${API}/celebrities/${encodeURIComponent(id)}`, input);
  }

  refresh(id: string, reset = false): Observable<Sheet> {
    return this.http.post<Sheet>(`${API}/celebrities/${encodeURIComponent(id)}/refresh`, null, { params: reset ? { reset: 1 } : {} });
  }

  remove(id: string): Observable<unknown> {
    return this.http.delete(`${API}/celebrities/${encodeURIComponent(id)}`);
  }

  credits(id: string): Observable<SheetCredit[]> {
    return this.http.get<SheetCredit[]>(`${API}/celebrities/${encodeURIComponent(id)}/credits`);
  }

  creditToMedia(id: string, creditId: string): Observable<MediaLink> {
    return this.http.post<MediaLink>(`${API}/celebrities/${encodeURIComponent(id)}/credits/${encodeURIComponent(creditId)}/media`, null);
  }

  /** Fiches Médias manquantes de la filmographie, créées en tâche de fond. */
  createMedia(id: string): Observable<{ mediaQueued: boolean }> {
    return this.http.post<{ mediaQueued: boolean }>(`${API}/celebrities/${encodeURIComponent(id)}/media`, null);
  }

  removeCredit(id: string, creditId: string): Observable<unknown> {
    return this.http.delete(`${API}/celebrities/${encodeURIComponent(id)}/credits/${encodeURIComponent(creditId)}`);
  }

  images(id: string, page = 1): Observable<GalleryPage> {
    return this.http.get<GalleryPage>(`${API}/celebrities/${encodeURIComponent(id)}/images`, { params: { page } });
  }

  importImages(id: string, source: Exclude<ImageSource, 'upload'>, refs: readonly string[]): Observable<{ items: GalleryImage[]; skipped: number }> {
    return this.http.post<{ items: GalleryImage[]; skipped: number }>(`${API}/celebrities/${encodeURIComponent(id)}/images`, { source, refs });
  }

  duplicates(id: string): Observable<DuplicateScan> {
    return this.http.get<DuplicateScan>(`${API}/celebrities/${encodeURIComponent(id)}/duplicates`);
  }

  removeDuplicates(id: string, ids: readonly string[]): Observable<{ removed: number; skipped: number }> {
    return this.http.post<{ removed: number; skipped: number }>(`${API}/celebrities/${encodeURIComponent(id)}/duplicates/remove`, { ids });
  }

  setImmichAlbum(id: string, albumId: string | null): Observable<{ immichAlbumId: string | null }> {
    return this.http.put<{ immichAlbumId: string | null }>(`${API}/celebrities/${encodeURIComponent(id)}/immich-album`, { albumId });
  }

  importImmichAlbum(id: string): Observable<ImmichAlbumImport> {
    return this.http.post<ImmichAlbumImport>(`${API}/celebrities/${encodeURIComponent(id)}/immich-album/import`, null);
  }

  /** Albums Immich, pour créer des fiches depuis leurs noms. */
  albums(): Observable<AlbumList> {
    return this.http.get<AlbumList>(`${API}/celebrities/immich-albums`);
  }

  /** Personne TMDB portant le nom d'un album. */
  albumMatch(name: string): Observable<AlbumMatch> {
    return this.http.get<AlbumMatch>(`${API}/celebrities/immich-albums/match`, { params: { name } });
  }

  /** Fiches créées et albums rattachés en tâche de fond (100 albums par appel au plus). */
  importAlbums(items: readonly AlbumTarget[]): Observable<{ queued: number; skipped: number }> {
    return this.http.post<{ queued: number; skipped: number }>(`${API}/celebrities/immich-albums/import`, { items });
  }

  upload(id: string, file: File, caption: string | null): Observable<GalleryImage> {
    const body = new FormData();
    body.append('file', file);
    if (caption) body.append('caption', caption);
    return this.http.post<GalleryImage>(`${API}/celebrities/${encodeURIComponent(id)}/images/upload`, body);
  }

  caption(imageId: string, caption: string | null): Observable<GalleryImage> {
    return this.http.patch<GalleryImage>(`${API}/images/${encodeURIComponent(imageId)}`, { caption });
  }

  retry(imageId: string): Observable<GalleryImage> {
    return this.http.post<GalleryImage>(`${API}/images/${encodeURIComponent(imageId)}/retry`, null);
  }

  removeImage(imageId: string): Observable<unknown> {
    return this.http.delete(`${API}/images/${encodeURIComponent(imageId)}`);
  }

  portrait(id: string, imageId: string): Observable<{ portraitUrl: string | null; portraitFullUrl: string | null }> {
    return this.http.put<{ portraitUrl: string | null; portraitFullUrl: string | null }>(`${API}/celebrities/${encodeURIComponent(id)}/portrait`, { imageId });
  }

  tmdbImages(id: string): Observable<TmdbCandidates> {
    return this.http.get<TmdbCandidates>(`${API}/celebrities/${encodeURIComponent(id)}/sources/tmdb`);
  }

  downloads(id: string, platform: string, author: string, offset = 0): Observable<DownloadCandidates> {
    return this.http.get<DownloadCandidates>(`${API}/celebrities/${encodeURIComponent(id)}/sources/downloads`, { params: { platform, author, offset } });
  }

  // Plugins de service facultatifs, appelés directement (leurs propres droits et limites s'appliquent).

  wikiSearch(query: string): Observable<WikiSearchResult[]> {
    return this.http.get<WikiSearchResult[]>(`${WIKI}/search`, { params: { q: query } });
  }

  commons(params: { category: string } | { q: string }, next: string | null): Observable<{ items: CommonsFile[]; next: string | null }> {
    return this.http.get<{ items: CommonsFile[]; next: string | null }>(`${WIKI}/commons`, { params: { ...params, ...(next ? { next } : {}) } });
  }

  commonsThumb(file: string, width: 120 | 330 | 500 | 960 = 330): string {
    return assetUrl(`${WIKI}/thumbnail/${width}?file=${encodeURIComponent(file)}`) ?? '';
  }

  openverse(q: string, page: number): Observable<{ items: OpenverseImage[]; page: number; pageCount: number; total: number }> {
    return this.http.get<{ items: OpenverseImage[]; page: number; pageCount: number; total: number }>(`${OPENVERSE}/search`, { params: { q, page } });
  }

  openverseThumb(id: string): string {
    return assetUrl(`${OPENVERSE}/images/${encodeURIComponent(id)}/thumb`) ?? '';
  }

  immichAlbums(): Observable<ImmichAlbum[]> {
    return this.http.get<ImmichAlbum[]>(`${IMMICH}/albums`);
  }

  immichPeople(page = 1): Observable<{ items: ImmichPerson[]; hasNextPage: boolean }> {
    return this.http.get<{ items: ImmichPerson[]; hasNextPage: boolean }>(`${IMMICH}/people`, { params: { page } });
  }

  immichAssets(filter: { album: string } | { person: string }, next: string | null): Observable<{ items: ImmichAsset[]; next: string | null }> {
    return this.http.get<{ items: ImmichAsset[]; next: string | null }>(`${IMMICH}/assets`, { params: { ...filter, ...(next ? { next } : {}) } });
  }

  immichThumb(id: string, size: 'thumbnail' | 'person' = 'thumbnail'): string {
    return assetUrl(`${IMMICH}/thumbnail/${size}/${encodeURIComponent(id)}`) ?? '';
  }
}

/** Message d'erreur de l'API ({error} ou {detail}), sinon le message par défaut. */
export function apiError(error: unknown, fallback: string): string {
  const body: unknown = error instanceof HttpErrorResponse ? error.error : null;
  if (typeof body === 'object' && body !== null) {
    const b = body as { error?: unknown; detail?: unknown };
    if (typeof b.error === 'string') return b.error;
    if (typeof b.detail === 'string') return b.detail;
  }
  return fallback;
}

/** API du plugin (HttpClient de l'hôte : session, XSRF et redirection 401 inclus). */
@Injectable({ providedIn: 'root' })
export class CelebritiesApi {
  private readonly http = inject(HttpClient);

  popular(page = 1): Observable<CelebrityPage> {
    return this.http.get<CelebrityPage>(`${API}/people/popular`, { params: { page } });
  }

  search(query: string, page = 1): Observable<CelebrityPage> {
    return this.http.get<CelebrityPage>(`${API}/people/search`, { params: { q: query, page } });
  }

  person(id: number): Observable<CelebrityDetail> {
    return this.http.get<CelebrityDetail>(`${API}/people/${id}`);
  }

  follows(): Observable<Celebrity[]> {
    return this.http.get<Celebrity[]>(`${API}/follows`);
  }

  follow(id: number): Observable<unknown> {
    return this.http.put(`${API}/follows/${id}`, null);
  }

  unfollow(id: number): Observable<unknown> {
    return this.http.delete(`${API}/follows/${id}`);
  }
}
