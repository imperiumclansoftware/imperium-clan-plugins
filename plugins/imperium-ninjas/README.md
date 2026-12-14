# API Ninjas (`imperium.ninjas`)

Plugin de **service** d'Imperium Clan Central : accès à [API Ninjas](https://api-ninjas.com) pour les autres plugins,
sans qu'ils gèrent la clé ni les quotas, plus quatre widgets d'accueil.

- Divertissement : citation du jour ou au hasard, faits, blagues, devinettes, culture générale, conseils, histoire
  (événement du jour, recherche d'événements).
- Lieux : géocodage (ville → coordonnées, fuseau), météo actuelle et prévisions sur 5 jours, qualité de l'air,
  heure dans le monde, jours fériés de l'année.
- Devises : taux de change quotidien, conversion.
- Personnalités (1.1) : recherche par nom (fortune estimée, taille, métiers), utilisée par Célébrités 2.0.
- Widgets : « Citation du jour », « Météo » (ville au choix, prévisions au verso), « Le saviez-vous ? » (fait, blague,
  devinette, culture générale, conseil ou histoire du jour), « Taux de change » (convertisseur au verso).

Seuls des paramètres ouverts à l'offre gratuite sont utilisés. Les réponses d'API Ninjas sont en anglais.

## Configuration

Administration › Plugins › Installés › API Ninjas › **Réglages** :

- **Clé d'API** (api-ninjas.com › compte › API Key) : chiffrée sur le serveur (ICC_DATA_KEY), jamais envoyée aux
  navigateurs.
- **Appels par heure / par mois** : quotas de votre offre (gratuite : 100 / 3 000). Chaque appel sortant en consomme
  un ; au-delà, le service répond « Quota atteint » sans interroger API Ninjas. Mois civil (UTC). Les compteurs sont
  gardés dans le cache applicatif : les vider les remet à zéro (API Ninjas reste juge et refuse au-delà de son quota).
- Par membre : 30 appels par 10 minutes.

## Offre gratuite : conditions à respecter

D'après la [grille tarifaire](https://api-ninjas.com/pricing) et les [conditions](https://api-ninjas.com/tos)
d'API Ninjas (lues en décembre 2026) :

- **Pas de mise en cache ni de conservation** des réponses : le plugin n'en garde aucune (`Cache-Control: no-store`),
  chaque affichage d'un widget est un appel. Les prévisions météo ne sont chargées qu'en retournant le widget.
- **Attribution obligatoire** : chaque widget affiche « Données fournies par API Ninjas » avec un lien
  (texte et lien fournis par `GET /status`).
- **Usage personnel et non commercial** uniquement ; les conditions (§ 3.1) interdisent aussi, sur l'offre gratuite,
  de partager ou distribuer les résultats à des tiers. Un site ouvert à plusieurs membres peut relever d'une offre
  payante : vérifiez auprès d'API Ninjas.

Documentation : [utiliser le service depuis un plugin](docs/index.md), [API REST](docs/api.md).
