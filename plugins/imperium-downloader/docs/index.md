# Téléchargeur de médias

## Fonctionnement

1. `POST /downloads` valide le lien (`Platform\MediaUrl` : hôtes et formes de chemin connus, lien reconstruit), applique
   les quotas puis crée un `MediaDownload` « en attente » et envoie `DownloadMediaMessage` dans la file `plugin_jobs`.
2. Le worker des tâches (`messenger:consume plugin_jobs`) exécute `Download\Downloader` : outils essayés dans l'ordre de
   la plateforme (Instagram : gallery-dl puis yt-dlp ; Facebook, TikTok : yt-dlp puis gallery-dl ; YouTube et audio :
   yt-dlp), avancement enregistré toutes les 2 s, annulation relue au même rythme.
3. `Download\Library` range les fichiers acceptés (type MIME réel) dans `{ICC_PLUGIN_DATA_DIR}/imperium.downloader/library/{id}/`
   et vérifie l'espace du membre. Les dossiers de travail (`work/`) sont toujours effacés.
4. Purge : après chaque tâche, au plus une fois par heure à la consultation, ou `bin/console imperium-downloader:purge`
   (cron). Elle efface les téléchargements expirés, ceux restés « en cours » après un arrêt du worker, et les dossiers
   orphelins.

## Dépannage

| Symptôme | Cause probable |
| --- | --- |
| Reste « En attente » | Le worker `plugin_jobs` ne tourne pas (service `jobs`, ou `tools/dev-jobs-worker.sh`). |
| « Outils de téléchargement absents » | yt-dlp et gallery-dl introuvables : image construite sans `ICC_MEDIA_TOOLS=1`. |
| « Contenu privé… » sur Instagram | Cookies absents ou expirés : renouvelez `sessionid` dans les réglages. |
| Échecs soudains sur une plateforme | yt-dlp/gallery-dl trop anciens : reconstruisez l'image. Le détail technique est visible des gestionnaires. |
