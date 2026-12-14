# Téléchargeur de médias (`imperium.downloader`)

Plugin de **fonctionnalité** d'Imperium Clan Central : les membres collent le lien d'une publication **Instagram,
Facebook, TikTok ou YouTube** et récupèrent ses vidéos, photos ou sa piste audio (MP3) dans leur bibliothèque.

- Bibliothèque partagée (1.5) : `Api\MediaLibrary` donne aux autres plugins (Célébrités) les images téléchargées
  par un membre, pour les importer.
- Téléchargement en tâche de fond (file `plugin_jobs` du cœur ≥ 0.1.4), avancement en direct, annulation, nouvel essai.
- Aperçu dans la page (images, lecteur vidéo / audio), visionneuse plein fenêtre (navigation entre les médias d’une
  publication : boutons, flèches du clavier, glissé tactile ; Échap pour fermer) et téléchargement de chaque fichier.
- Bibliothèque regroupée par réseau social (onglets) puis par compte ; retrait d'un média d'un carrousel.
- Parcours d'un compte public (profil Instagram ou TikTok, chaîne YouTube, photos d'une page Facebook) : vignettes,
  aperçu plein fenêtre, lien vers chaque publication et ajout à la bibliothèque en un clic.
- Widget d’accueil « Derniers comptes téléchargés » (plusieurs instances, réseau au choix pour chacune) : carrousel d’une image
  par compte, tirée de son dernier téléchargement, avec un lien vers ses publications dans la bibliothèque
  (`/p/imperium.downloader?platform=…&account=…`).
- Conservation limitée (30 jours par défaut), espace et nombre de téléchargements limités par membre.
- Droits `download` (rôle « Utilisateur du téléchargeur ») et `manage` (« Gestionnaire » : tous les téléchargements,
  état des outils, détail technique des erreurs).

## Prérequis serveur

`yt-dlp` (vidéos, audio), `gallery-dl` (photos, carrousels) et `ffmpeg` (fusion audio/vidéo, MP3), cherchés dans le
PATH et dans `/opt/media-tools/bin`. Image Docker : `docker compose build --build-arg ICC_MEDIA_TOOLS=1` (ou
`ICC_MEDIA_TOOLS=1` dans `docker/.env`), puis lancer le service `jobs`. Reconstruisez régulièrement l'image : les
plateformes changent souvent et yt-dlp suit.

## Configuration

Administration › Plugins › Téléchargeur de médias › **Réglages** : plateformes autorisées, définition maximale, taille
et durée maximales, délai, conservation, quotas. **Cookies** (facultatifs, chiffrés) : collez l'en-tête `Cookie` d'un
compte dédié (outils de développement du navigateur › Réseau › une requête vers la plateforme). Instagram refuse
presque toujours les visiteurs anonymes : `sessionid=…` suffit pour une publication ; parcourir un profil demande
l'en-tête complet (`sessionid`, `csrftoken`, `ds_user_id`, `mid`…). N'utilisez pas un compte personnel.

## Usage responsable

Ne téléchargez que des contenus que vous avez le droit de conserver (droit d'auteur, droit à l'image, conditions
d'utilisation des plateformes). Les contenus protégés par DRM ne sont pas pris en charge.
