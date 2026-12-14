# TMDB (`imperium.tmdb`)

Plugin de **service** d'Imperium Clan Central : accès à [The Movie Database](https://www.themoviedb.org/) pour les
autres plugins, sans qu'ils gèrent la clé, le cache ni les quotas.

- Films, séries (saisons, épisodes), personnes : recherche, fiches détaillées, tendances, listes populaires ;
  distribution et équipe complètes, images et vidéos d'une œuvre (1.3).
- Widget « Tendances TMDB » : carrousel d'affiches (1.4 ; défilement automatique au choix), recherche au verso.
- Genres, configuration des images ; images servies par l'instance (proxy).
- Langue des réponses = langue de l'utilisateur (plugin Traductions), région réglable.
- Réponses en cache (fiches : durée réglable ; recherches : 30 min), débit limité (40 appels/s vers TMDB,
  120 appels/min par membre).

## Configuration

Administration › Plugins › Installés › TMDB › **Réglages** : jeton d'accès en lecture de l'API (v4), créé sur
themoviedb.org (Paramètres › API). Il est chiffré sur le serveur (ICC_DATA_KEY) et n'est jamais envoyé aux navigateurs.

## Attribution

Les conditions de TMDB imposent d'afficher, là où les données sont présentées, le logo TMDB et la mention :
« This product uses the TMDB API but is not endorsed or certified by TMDB. » (traduite par `GET /status`).
