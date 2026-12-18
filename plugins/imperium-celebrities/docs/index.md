# Célébrités

Fiches locales de personnalités : données réunies depuis plusieurs sources, galerie d'images et filmographie.

## Créer une fiche

- **Découvrir** : cherchez une personnalité sur TMDB, ouvrez-la, puis « Créer la fiche ».
- **Fiches › Nouvelle fiche** : recherche TMDB, recherche Wikidata (si le plugin Wikipédia est actif) ou saisie
  d'un simple nom pour une personnalité absente des sources.

Une fiche déjà créée pour la même personne (même identifiant TMDB ou Wikidata) est réutilisée, jamais dupliquée.

## Sources des données

| Source | Plugin | Données |
| --- | --- | --- |
| TMDB | `imperium.tmdb` (requis) | nom, biographie, naissance / décès, lieu, genre, autres noms, réseaux, filmographie, photo |
| Wikidata / Wikipédia | `imperium.wikipedia` | nom de naissance, nationalités, métiers, taille, site officiel, réseaux, résumé de l'article, catégorie Commons, portrait |
| API Ninjas | `imperium.ninjas` (clé configurée) | fortune estimée ; à défaut taille, métiers, nationalité |

« Actualiser depuis les sources » relit toutes les sources actives ; l'état de chacune (à jour, aucune donnée, en
échec) est affiché sur la fiche. Une source en échec n'efface rien.

Les champs modifiés à la main sont **verrouillés** : les actualisations ne les remplacent plus. « Revenir aux
données des sources » les déverrouille et relit les sources.

> API Ninjas : l'offre gratuite n'autorise pas l'usage commercial. Wikipédia : les résumés sont sous licence
> CC BY-SA (attribution affichée sous la biographie).

## Galerie

« Ajouter des images » propose les sources disponibles pour le membre :

- **TMDB** : photos de profil de la personnalité ;
- **Openverse** (plugin Openverse) : photos sous licence libre (Flickr, Commons, musées…) trouvées par mots-clés, le nom de la fiche par défaut ; auteur, licence et page d'origine gardés ;
- **Wikimedia Commons** : catégorie Commons de la personnalité ou recherche par mots-clés (auteur et licence gardés) ;
- **Immich** : un album ou une personne reconnue de votre serveur Immich (droit `imperium.immich.browse`) ;
- **Téléchargements** : vos médias téléchargés (droit `imperium.downloader.download`), filtrés par défaut sur le
  compte de la fiche (Instagram, Facebook, TikTok, YouTube) ;
- **Envoyer des images** : JPEG, PNG ou WebP de 25 Mo au plus.

**Importer depuis les albums Immich** (onglet Fiches, 2.11) crée les fiches à partir des noms de vos albums : un
album « Emma Watson » ou « Emma Watson (2019) » est associé à la fiche existante du même nom, sinon à la personne
TMDB la plus connue portant exactement ce nom. Les propositions s'affichent avant l'import : les albums dont le nom
n'est pas celui d'une personne sont ignorés, les homonymes restent décochés et une autre personne peut être choisie.
La fiche est ensuite créée en tâche de fond, l'album lui est rattaché et ses photos sont copiées dans la galerie.

Les images sont **copiées** dans le stockage du plugin (`ICC_PLUGIN_DATA_DIR/imperium.celebrities`) par une tâche de
fond (service `jobs` en Docker) : la galerie reste complète même si la source disparaît. 1 000 images au plus par
fiche ; une image identique (même contenu) n'est ajoutée qu'une fois. La première image copiée devient le portrait ;
« Utiliser comme portrait » le change.

## Filmographie

La fiche se lit en onglets : **Biographie**, **Galerie**, **Films** et **Séries TV**. Les œuvres viennent de TMDB
(remplacées à chaque actualisation) et s'affichent en cartes, des plus récentes aux plus anciennes. Quand le plugin
**Médias** est actif, une carte ouvre la fiche Médias de l'œuvre (images, distribution, équipe technique) ; si
cette fiche n'existe pas encore, le clic la crée (droit `imperium.media.edit`), sinon la carte renvoie vers TMDB.

## Widget du tableau de bord

Ajoutez le widget **Célébrités** depuis « Personnaliser » sur l'accueil : carrousel des dernières fiches ou des
prochains anniversaires (réglage de chaque widget, avec défilement automatique facultatif). Le widget
**Anniversaires de la semaine** liste, jour par jour du lundi au dimanche, les personnalités qui fêtent leur
anniversaire cette semaine (date de naissance complète, personnes en vie).

## Droits

- Lecture des fiches, galeries, filmographies : tout membre connecté.
- `imperium.celebrities.edit` (rôle « Éditeur Célébrités ») : création, modification, actualisation, suppression,
  galeries.

## Données

Tables `plugin_imperium_celebrities_celebrity`, `_image`, `_credit` (et `_follow` pour les suivis) ; images dans le
stockage du plugin, effacé à la désinstallation (les tables sont conservées, ADR 0003).
