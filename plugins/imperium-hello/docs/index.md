# Utiliser les salutations

Plugin d'exemple : il montre une entité, une migration, une API protégée par des droits et une page Angular.

## API

Sous `/api/ext/imperium.hello` :

- `GET /greetings` — droit `imperium.hello.greetings.view` — les 50 dernières salutations :
  `[ { "id", "message", "author", "createdAt" } ]` (`author` = nom affiché de l'auteur).
- `POST /greetings` — droit `imperium.hello.greetings.create` — corps `{ "message": "Ave !" }`
  (140 caractères au plus) ; réponse 201 avec la salutation créée, 422 si le message est vide ou trop long.

## Droits et rôle

Le rôle **Saluteur** accorde les deux droits. Pour une simple lecture, créez un rôle avec seulement
`imperium.hello.greetings.view`.

## Interface

La page `/p/imperium.hello` affiche les salutations et, si l'utilisateur a le droit de saluer, le formulaire.
Elle lit les droits de l'utilisateur dans `GET /api/session` (`user.permissions`) pour masquer le formulaire ;
l'API reste seule garante du droit.
