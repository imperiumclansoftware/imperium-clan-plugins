# Wikipedia

Service partagé : il n'ajoute pas de page, il fournit Wikipédia, Wikidata et Wikimedia Commons aux autres plugins
(Célébrités : données des fiches et images de la galerie).

## Réglages

| Réglage | Rôle |
| --- | --- |
| Langue de Wikipedia | Code (`fr`, `en`…). Vide : langue de chaque membre, puis l'anglais si l'article n'existe pas. |
| Contact pour Wikimedia | E-mail ou site de l'administrateur, ajouté à l'en-tête User-Agent (politique de Wikimedia). Recommandé : sans contact, Wikimedia limite plus vite. |
| Durée du cache | 1 à 168 heures (24 par défaut). |

Aucune clé n'est nécessaire. Le serveur doit pouvoir joindre `*.wikipedia.org`, `www.wikidata.org`,
`commons.wikimedia.org`, `upload.wikimedia.org` (originaux) et `thumb.wikimedia.org` (vignettes).

## Licences

Les textes de Wikipédia sont sous licence CC BY-SA ; les images de Commons ont chacune leur auteur et leur licence,
renvoyés avec l'image : les plugins qui les affichent doivent les citer (Célébrités les garde avec chaque image).

## Limites

120 appels par minute et par membre ; débit sortant vers Wikimedia lissé (10 requêtes par seconde, pointes à 20).
Les images téléchargées sont plafonnées à 25 Mo et leur type réel (JPEG, PNG, WebP) est vérifié.

Wikimedia n'accepte que ses largeurs de vignettes standard (120, 250, 330, 500, 960, 1280, 1920…) et limite
fortement les originaux pour les clients automatisés : le plugin arrondit les largeurs demandées et, si un original
est refusé, se replie sur la plus grande vignette standard. Renseigner le contact relève nettement ces limites.
