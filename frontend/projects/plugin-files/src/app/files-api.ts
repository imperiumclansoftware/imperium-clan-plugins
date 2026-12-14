import { HttpClient, HttpResponse } from '@angular/common/http';
import { UiFileEntry, UiFileListing, UiFileSource, UiFileUploadEvent, uiHttpFileSource } from 'ic-angular-uikit';
import { Observable, map, tap } from 'rxjs';
import { assetUrl } from './asset';

export const DOMAIN = 'imperium.files';
export const API = '/api/ext/imperium.files';

/** Actions permises dans le dossier affiché (le serveur revérifie toujours). */
export interface FolderRights {
  readonly create: boolean;
  readonly rename: boolean;
  readonly move: boolean;
  readonly remove: boolean;
  readonly upload: boolean;
}

export const NO_RIGHTS: FolderRights = { create: false, rename: false, move: false, remove: false, upload: false };

interface Listing extends UiFileListing {
  readonly can: FolderRights;
  readonly accept: string | null;
}

export const sameRights = (a: FolderRights, b: FolderRights): boolean =>
  a.create === b.create && a.rename === b.rename && a.move === b.move && a.remove === b.remove && a.upload === b.upload;

/** Adresses renvoyées par l'API (/api/…) rendues relatives au <base href> de l'application. */
function withAssets(entry: UiFileEntry): UiFileEntry {
  return {
    ...entry,
    url: assetUrl(entry.url) ?? undefined,
    thumbnailUrl: assetUrl(entry.thumbnailUrl) ?? undefined,
  };
}

/** Élément envoyé (seul ou dans la réponse HTTP finale) : adresses adaptées comme celles du listing. */
function uploaded(event: UiFileUploadEvent): UiFileEntry | UiFileUploadEvent {
  if (event instanceof HttpResponse) {
    const body = event.body as UiFileEntry | null;
    return body && typeof body === 'object' && 'kind' in body ? event.clone({ body: withAssets(body) }) : event;
  }
  return typeof event === 'object' && 'kind' in event ? withAssets(event) : event;
}

/**
 * Source du gestionnaire de fichiers : contrat `uiHttpFileSource`, mais seules les actions permises dans le dossier
 * affiché sont fournies (`ui-file-manager` masque les autres). `onListing` reçoit les droits de chaque dossier lu.
 */
export function filesSource(http: HttpClient, rights: FolderRights, onListing: (rights: FolderRights, accept: string) => void): UiFileSource {
  const base = uiHttpFileSource(http, API);
  const list = (folderId: string | null): Observable<UiFileListing> =>
    http.get<Listing>(`${API}/`, { params: folderId ? { folder: folderId } : {} }).pipe(
      tap((l) => onListing(l.can, l.accept ?? '')),
      map((l) => ({ items: l.items.map(withAssets), path: l.path })),
    );
  const upload = base.upload;
  return {
    list,
    ...(rights.create ? { createFolder: base.createFolder } : {}),
    ...(rights.rename ? { rename: base.rename } : {}),
    ...(rights.move ? { move: base.move } : {}),
    ...(rights.remove ? { remove: base.remove } : {}),
    ...(rights.upload && upload
      ? { upload: (parentId: string | null, file: File) => upload(parentId, file).pipe(map(uploaded)) }
      : {}),
  };
}
