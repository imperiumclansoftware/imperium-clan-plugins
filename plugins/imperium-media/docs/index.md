# Médias

Fiches locales de films et de séries TV, tenues par les éditeurs de l'instance.

## Ajouter une fiche

- **Ajouter depuis TMDB** : cherchez le film ou la série, puis « Ajouter ». Une œuvre déjà présente (même
  identifiant TMDB) ouvre sa fiche existante.
- **Fiche manuelle** : pour une œuvre absente de TMDB ; tous les champs se saisissent à la main.
- Depuis une fiche **Célébrités** : ouvrir la carte d'un film ou d'une série qui n'a pas encore de fiche la crée.

## Onglets de la fiche

- **Médias** : affiches (20), images de fond (30) et logos (10) de TMDB, dans la langue du membre, en anglais ou
  sans texte. Ils sont copiés dans l'instance en tâche de fond (« Copie… » le temps de la copie) puis s'ouvrent dans
  une visionneuse avec téléchargement. Les vidéos (bandes-annonces, extraits…) sont des liens vers YouTube ou Vimeo :
  elles ne sont ni copiées ni intégrées.
- **Distribution** : tous les rôles ; pour une série, les rôles de toutes les saisons et leur nombre d'épisodes.
- **Équipe technique** : toute l'équipe, regroupée par département (réalisation, scénario, production, image…).

Les images sont resynchronisées à chaque actualisation depuis TMDB.

## Modifier et actualiser

Les champs modifiés à la main sont **verrouillés** (icône de cadenas) : « Actualiser depuis TMDB » met à jour le reste
de la fiche sans les toucher. « Revenir aux données de TMDB » déverrouille tous les champs puis actualise.

## Célébrités

Si le plugin Célébrités est actif, chaque membre de la distribution ou de l'équipe qui a une fiche de célébrité y
renvoie ; les autres ouvrent la page TMDB de la personne dans Célébrités.

## Widget du tableau de bord

Le widget **Médias** (« Personnaliser » sur l'accueil) affiche un carrousel d'affiches : dernières fiches,
dernières sorties ou mieux notées, pour les films, les séries ou les deux.

## Droits

- **Lecteur Médias** (`imperium.media.view`) : consulter les fiches.
- **Éditeur Médias** (`imperium.media.edit`) : créer, modifier, actualiser, supprimer.

## Données

Tables `plugin_imperium_media_item` et `plugin_imperium_media_image` (1.1) ; affiches, images de fond et images de l'onglet Médias dans le stockage du plugin
(`ICC_PLUGIN_DATA_DIR/imperium.media`), effacé à la désinstallation (la table est conservée, ADR 0003). Données et
images de TMDB : attribution affichée sur chaque fiche.
