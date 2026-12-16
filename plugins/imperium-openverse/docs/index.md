# Openverse

Service partagé : il n'ajoute pas de page, il fournit aux autres plugins la recherche de photos sous licence libre
d'[Openverse](https://openverse.org) (Célébrités : source « Openverse » de la galerie).

## Réglages

| Réglage | Rôle |
| --- | --- |
| Licences acceptées | Toutes les licences libres (y compris « pas d'utilisation commerciale » et « pas de modification »), utilisation commerciale autorisée, ou modification autorisée. |
| Inclure les contenus sensibles | Images marquées comme sensibles par Openverse ou leur source. Désactivé par défaut. |
| Durée du cache | 1 à 168 heures (24 par défaut). |

Aucune clé n'est nécessaire : l'accès anonyme d'Openverse autorise 100 requêtes par minute et 1 000 par jour pour
l'instance, et 240 résultats par recherche. Le serveur doit pouvoir joindre `api.openverse.org` (seul hôte contacté,
images comprises).

## Licences

Openverse ne vérifie pas les licences et ne cautionne pas les contenus : chaque image garde son auteur, sa licence et
sa page d'origine (Célébrités les enregistre avec la copie). Certaines licences interdisent l'utilisation
commerciale (NC) ou la modification (ND) : choisissez le réglage « Licences acceptées » en conséquence.
