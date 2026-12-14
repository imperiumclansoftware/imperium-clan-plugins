# Wikipedia (`imperium.wikipedia`) — 1.0

Plugin de service (sans interface) : Wikipédia, Wikidata et Wikimedia Commons pour les autres plugins.

- **Articles** : recherche et résumé (extrait, image, lien), dans la langue réglée ou celle du membre, repli en anglais.
- **Personnes (Wikidata)** : dates et lieux de naissance / décès, nom de naissance, nationalités, métiers, taille,
  site officiel, identifiants (TMDB, IMDb) et réseaux sociaux, catégorie Commons, portrait ; recherche par
  identifiant externe (ex. TMDB `P4985`).
- **Commons** : images d'une catégorie ou d'une recherche, avec auteur, licence et lien de licence ; vignettes
  servies par l'instance (CSP `img-src 'self'`), téléchargement plafonné (25 Mo, JPEG / PNG / WebP).
- Réponses en cache (24 h par défaut), débit sortant limité, adresses vérifiées (hôtes Wikimedia uniquement).

Utilisé par Célébrités 2.0 (dépendance facultative).

## Réglages

`language` (vide : langue du membre), `contact` (recommandé : ajouté au User-Agent comme le demande Wikimedia),
`cacheHours`.

## Publication

```bash
php ../imperium-clan-market/tools/pack-plugin.php plugins/imperium-wikipedia
```
