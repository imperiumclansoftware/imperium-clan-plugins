# API REST

Routes montées sous `/api/ext/imperium.ninjas`, pour tout membre connecté (pas de droit particulier), 30 appels par
membre et par 10 minutes, dans la limite des quotas du compte. Réponses : JSON d'API Ninjas (en anglais),
`Cache-Control: no-store` ; erreurs `{ "error": "message traduit" }` : 422 paramètres invalides, 429 quota, 503 non
configuré, 404 aucun résultat, 502 API Ninjas injoignable ou clé refusée.

| Route | Réponse |
| --- | --- |
| `GET /status` | `{ configured, usage: {month, used, limit, hourLimit}, attribution: {text, url} }` (n'interroge pas API Ninjas) |
| `GET /quotes/today`, `GET /quotes/random?categories=` | une citation |
| `GET /{facts\|jokes\|trivia}/{today\|random}` | un fait, une blague, une question |
| `GET /{riddles\|advice}/{today\|random}` | une devinette, un conseil (au hasard dans les deux cas) |
| `GET /history/today` | un événement survenu ce jour-là |
| `GET /history/events?text=&year=&month=&day=` | 10 événements au plus |
| `GET /geocoding?city=&country=` | lieux |
| `GET /geocoding/reverse?lat=&lon=` | lieu le plus proche |
| `GET /weather?lat=&lon=` | météo actuelle |
| `GET /weather/forecast?lat=&lon=` | prévisions (5 jours, pas de 3 h) |
| `GET /air-quality?lat=&lon=` | qualité de l'air |
| `GET /exchange-rate?from=EUR&to=USD` | taux quotidien |
| `GET /convert?from=&to=&amount=` | conversion |
| `GET /world-time?timezone=` (ou `lat`/`lon`, ou `city`) | heure locale |
| `GET /public-holidays?country=FR&subdivision=` | jours fériés de l'année |
| `GET /celebrities?name=` (1.1) | personnalités dont le nom correspond : fortune estimée, taille, métiers, nationalité, dates… (utilisé par Célébrités) |
