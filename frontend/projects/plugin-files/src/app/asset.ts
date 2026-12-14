import { Pipe, PipeTransform } from '@angular/core';

/**
 * Chemin d'API absolu (/api/…, renvoyé par le serveur) → adresse relative au <base href> : l'application peut être
 * servie sous un sous-chemin (proxy). Les autres adresses (déjà adaptées, externes) sont rendues telles quelles.
 */
export function assetUrl(path: string | null | undefined): string | null {
  if (!path) {
    return null;
  }
  if (!path.startsWith('/api/')) {
    return path;
  }
  const url = new URL(path.slice(1), document.baseURI);
  return url.pathname + url.search;
}

@Pipe({ name: 'asset' })
export class AssetPipe implements PipeTransform {
  transform(path: string | null | undefined): string | null {
    return assetUrl(path);
  }
}
