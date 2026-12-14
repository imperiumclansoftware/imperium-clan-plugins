# Fichiers (`imperium.files`) — 1.0

Plugin de fonctionnalité : gestionnaire de fichiers (composant `ui-file-manager` d'ic-angular-uikit).

- **Espace partagé** : dossiers et fichiers libres de l'instance — créer, envoyer (25 Mo par fichier), renommer,
  déplacer, supprimer, télécharger ; aperçu des images, vidéos et sons.
- **Dossiers des plugins** : chaque plugin qui implémente `App\Plugin\Sdk\Files\FileProvider` (cœur ≥ 0.1.9,
  ADR 0013) y publie ses fichiers. Célébrités 2.2 : un dossier par fiche avec sa galerie rangée par source ;
  Médias 1.2 : un dossier par film ou série (affiche, fond, affiches, fonds, logos). On y parcourt, télécharge,
  envoie (galeries : dossier « Envoyées ») et supprime selon les droits du plugin concerné.

## Droits

`imperium.files.view` (rôle « Lecteur Fichiers ») : parcourir et télécharger. `imperium.files.manage` (rôle
« Gestionnaire Fichiers ») : modifier l'espace partagé. Les dossiers d'un plugin demandent en plus ses droits
(lecture des Médias, édition des fiches de célébrités…).

## Publication

```bash
cd frontend && npx ng build plugin-files && cd ..
php ../imperium-clan-market/tools/pack-plugin.php plugins/imperium-files frontend/dist/plugin-files/browser
```
