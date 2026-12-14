import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { i18nKey } from 'icc-sdk';
import { Observable } from 'rxjs';

export const DOMAIN = 'imperium.downloader';
const API = '/api/ext/imperium.downloader';

export const PERMISSIONS = { download: 'imperium.downloader.download', manage: 'imperium.downloader.manage' } as const;

export type PlatformId = 'instagram' | 'facebook' | 'tiktok' | 'youtube';
export type Mode = 'media' | 'audio';
export type Status = 'queued' | 'running' | 'done' | 'failed' | 'cancelled';

export interface ToolStatus {
  readonly available: boolean;
  readonly version: string | null;
}

export interface DownloaderStatus {
  /** Au moins un outil de téléchargement installé sur le serveur. */
  readonly ready: boolean;
  /** yt-dlp + ffmpeg : extraction audio possible. */
  readonly audio: boolean;
  readonly platforms: readonly { readonly id: PlatformId; readonly label: string; readonly cookies: boolean }[];
  readonly usedBytes: number;
  readonly quotaBytes: number;
  readonly maxFileSizeBytes: number;
  readonly retentionDays: number;
  readonly dailyLimit: number;
  /** Gestionnaires seulement. */
  readonly tools?: Readonly<Record<'yt-dlp' | 'gallery-dl' | 'ffmpeg', ToolStatus>>;
}

export interface MediaFile {
  readonly id: string;
  readonly name: string;
  readonly mime: string;
  readonly size: number;
  readonly kind: 'video' | 'audio' | 'image' | string;
  /** Chemin absolu de l'API (/api/ext/…) : passer par fileUrl() pour l'adapter au <base href>. */
  readonly href: string;
}

export interface MediaDownload {
  readonly id: string;
  readonly url: string;
  readonly platform: PlatformId;
  readonly mode: Mode;
  readonly status: Status;
  readonly progress: number | null;
  readonly title: string | null;
  readonly author: string | null;
  readonly error: string | null;
  readonly errorDetail: string | null;
  readonly files: readonly MediaFile[];
  readonly totalSize: number;
  readonly owner: string | null;
  readonly createdAt: string;
  readonly finishedAt: string | null;
  readonly expiresAt: string | null;
}

export interface DownloadPage {
  readonly items: readonly MediaDownload[];
  readonly total: number;
  readonly page: number;
  /** Téléchargements par réseau social (même portée, sans filtre de plateforme). */
  readonly counts: Readonly<Record<PlatformId, number>>;
  /** Comptes (auteurs) du réseau affiché, les plus fournis d'abord ; author null : auteur inconnu. */
  readonly accounts: readonly { readonly author: string | null; readonly count: number }[];
}

/** Compte récemment téléchargé (widget) : son dernier téléchargement terminé et son nombre de publications. */
export interface LatestAccount {
  readonly author: string;
  readonly count: number;
  readonly download: MediaDownload;
}

/** Filtre de compte : undefined = tous, null = auteur inconnu. */
export type AccountFilter = string | null | undefined;

export const PLATFORM_IDS: readonly PlatformId[] = ['instagram', 'facebook', 'tiktok', 'youtube'];

export const PLATFORM_LABELS: Readonly<Record<PlatformId, string>> = {
  instagram: 'Instagram',
  facebook: 'Facebook',
  tiktok: 'TikTok',
  youtube: 'YouTube',
};

export const STATUSES: Readonly<Record<Status, { readonly label: string; readonly tone: 'neutral' | 'primary' | 'success' | 'warning' | 'danger' }>> = {
  queued: { label: i18nKey('En attente'), tone: 'neutral' },
  running: { label: i18nKey('En cours'), tone: 'primary' },
  done: { label: i18nKey('Terminé'), tone: 'success' },
  failed: { label: i18nKey('Échec'), tone: 'danger' },
  cancelled: { label: i18nKey('Annulé'), tone: 'warning' },
};

/** Publication d'un compte parcouru (aperçu : rien n'est téléchargé tant que le membre ne le demande pas). */
export interface AccountPost {
  readonly id: string;
  /** Lien de la publication, déjà normalisé par le serveur. */
  readonly url: string;
  readonly title: string | null;
  readonly date: string | null;
  readonly kind: 'video' | 'image';
  /** Nombre de médias (carrousel). */
  readonly count: number;
  readonly duration: number | null;
  /** Vignette relayée par l'instance (chemin absolu de l'API) : passer par apiUrl(). */
  readonly thumbnail: string | null;
  readonly downloadable: boolean;
}

export interface AccountListing {
  readonly account: { readonly platform: PlatformId; readonly name: string; readonly title: string | null; readonly url: string };
  readonly page: number;
  readonly hasMore: boolean;
  readonly posts: readonly AccountPost[];
}

/** Chemin absolu de l'API (/api/…) adapté au <base href> (application servie sous un sous-chemin). */
export function apiUrl(href: string): string {
  const url = new URL(href.replace(/^\//, ''), document.baseURI);
  return url.pathname + url.search;
}

/** URL d'un fichier servie par l'instance, relative à <base href> (application servie sous un sous-chemin). */
export function fileUrl(file: MediaFile, inline = false): string {
  return apiUrl(inline ? `${file.href}?inline=1` : file.href);
}

/** API du plugin (HttpClient de l'hôte : session, XSRF et redirection 401 inclus). */
@Injectable({ providedIn: 'root' })
export class DownloaderApi {
  private readonly http = inject(HttpClient);

  status(): Observable<DownloaderStatus> {
    return this.http.get<DownloaderStatus>(`${API}/status`);
  }

  latestAccounts(scope: 'mine' | 'all', platform: PlatformId | ''): Observable<{ accounts: readonly LatestAccount[] }> {
    return this.http.get<{ accounts: readonly LatestAccount[] }>(`${API}/widget/latest-accounts`, { params: { scope, platform } });
  }

  session(): Observable<{ user: { permissions: string[] } | null }> {
    return this.http.get<{ user: { permissions: string[] } | null }>('/api/session');
  }

  list(scope: 'mine' | 'all', platform: PlatformId | '', account: AccountFilter, page = 1, size = 20): Observable<DownloadPage> {
    const params: Record<string, string | number | boolean> = { scope, platform, page, size };
    if (account === null) {
      params['unknownAuthor'] = true;
    } else if (account !== undefined) {
      params['author'] = account;
    }
    return this.http.get<DownloadPage>(`${API}/downloads`, { params });
  }

  get(id: string): Observable<MediaDownload> {
    return this.http.get<MediaDownload>(`${API}/downloads/${id}`);
  }

  create(url: string, mode: Mode): Observable<MediaDownload> {
    return this.http.post<MediaDownload>(`${API}/downloads`, { url, mode });
  }

  cancel(id: string): Observable<MediaDownload> {
    return this.http.post<MediaDownload>(`${API}/downloads/${id}/cancel`, null);
  }

  retry(id: string): Observable<MediaDownload> {
    return this.http.post<MediaDownload>(`${API}/downloads/${id}/retry`, null);
  }

  browse(account: string, platform: PlatformId | '', page = 1): Observable<AccountListing> {
    return this.http.get<AccountListing>(`${API}/accounts`, { params: { account, platform, page } });
  }

  /** Retire un média d'une publication à plusieurs médias ; renvoie le téléchargement mis à jour. */
  removeFile(id: string, fileId: string): Observable<MediaDownload> {
    return this.http.delete<MediaDownload>(`${API}/downloads/${id}/files/${fileId}`);
  }

  remove(id: string): Observable<unknown> {
    return this.http.delete(`${API}/downloads/${id}`);
  }
}
