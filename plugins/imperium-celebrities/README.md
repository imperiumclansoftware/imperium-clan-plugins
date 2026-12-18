# Célébrités (`imperium.celebrities`) — 2.4

Plugin de fonctionnalité : fiches locales de personnalités, avec galerie d'images et filmographie.

- **Fiches** : créées depuis TMDB, depuis Wikidata (personnalités absentes de TMDB) ou à la main. Données fusionnées :
  TMDB (nom, biographie, dates, lieu de naissance, genre, autres noms, réseaux sociaux, filmographie, photo),
  Wikidata / Wikipédia (nom de naissance, nationalités, métiers, taille, site officiel, réseaux sociaux, résumé de
  l'article), API Ninjas (fortune estimée ; à défaut taille, métiers, nationalité). Les champs modifiés à la main
  sont verrouillés : les actualisations ne les écrasent plus (« Revenir aux données des sources » les libère).
- **Réseaux sociaux** : Instagram, X, Facebook, TikTok, YouTube, Threads, Bluesky, LinkedIn… repris de TMDB et de
  Wikidata, modifiables.
- **Galerie** : images copiées dans le stockage du plugin (jamais liées à distance), avec source, auteur et licence :
  photos TMDB, Wikimedia Commons, Openverse (photos sous licence libre), album ou personne Immich, médias téléchargés par le membre (filtrés par les comptes
  de la fiche), ou envoi de fichiers (JPEG, PNG, WebP, 25 Mo au plus). Copie en tâche de fond ; choix du portrait.
- **Import depuis les albums Immich** (2.11) : fiches créées depuis les noms des albums (fiche existante du même nom,
  sinon personne TMDB au nom identique ; propositions vérifiées avant l'import), album rattaché et photos importées.
- **Fiche en onglets** (2.1) : Biographie, Galerie, Films, Séries TV. Les œuvres sont des cartes qui ouvrent la fiche
  du plugin Médias ; sans fiche, la carte la crée (droit `imperium.media.edit`) ou renvoie vers TMDB.
- **Dossiers** (2.2, cœur ≥ 0.1.9, ADR 0013) : un dossier par fiche au nom de la personnalité, galerie rangée par
  source (`<Nom>/Galerie/{Envoyées,Téléchargements,Immich,TMDB,Wikimedia,Openverse}/`), renommé avec la fiche ; parcourable dans
  le plugin **Fichiers** (`imperium.files`), où l'on peut envoyer dans « Envoyées » et supprimer. Les images
  existantes sont rangées en tâche de fond.
- **Widget « Célébrités »** (2.3) du tableau de bord : carrousel de portraits — dernières fiches ou prochains
  anniversaires (date, âge atteint), défilement automatique au choix ; chaque portrait ouvre la fiche.
- **Widget « Anniversaires de la semaine »** (2.4) : personnes en vie nées un jour de la semaine en cours (lundi →
  dimanche), regroupées par jour avec l'âge atteint ; aujourd'hui mis en avant.
- **Découvrir** (personnalités populaires et recherche TMDB) et **Suivies** (par membre) sont conservés.

## Dépendances

- Requise : `imperium.tmdb ^1.2` (installée automatiquement).
- Facultatives (cœur ≥ 0.1.8, ADR 0012) — chaque fonction apparaît quand le plugin est actif :
  `imperium.wikipedia ^1.0`, `imperium.ninjas ^1.1`, `imperium.immich ^1.0`, `imperium.downloader ^1.5`,
  `imperium.media ^1.0`.

## Droits

Lecture : tout membre connecté. `imperium.celebrities.edit` (rôle « Éditeur Célébrités ») : créer, modifier,
actualiser, supprimer les fiches et gérer les galeries. Importer depuis Immich demande aussi
`imperium.immich.browse` ; depuis les téléchargements, `imperium.downloader.download` (seuls les médias du membre).

## Publication

```bash
cd frontend && npx ng build plugin-celebrities && cd ..
php ../imperium-clan-market/tools/pack-plugin.php plugins/imperium-celebrities frontend/dist/plugin-celebrities/browser
```
