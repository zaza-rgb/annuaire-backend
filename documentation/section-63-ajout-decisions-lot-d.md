### Décisions du 08/12/2026 : justificatifs et brouillons périmés

**Suppression d'un justificatif** (`DELETE /organizer/events/{id}/documents/{documentId}`)
- Autorisée seulement pour un événement en `draft`, `rejected` ou `complement_requested`.
- En `pending`, `approved` ou `unpublished` : `409`, `code: document_locked`, message « Les justificatifs ne peuvent plus être supprimés : ils font partie du dossier examiné par l'administrateur. Tu peux en ajouter un nouveau. »
- L'ajout reste possible (5 justificatifs au maximum, `409 document_limit` au-delà).
- Un événement annulé ou terminé reste refusé en `409` (inchangé).

**Brouillon dont la date de fin est passée**
- `PUT /organizer/events/{id}` sans `starts_at` ni `ends_at` : `409`, `code: draft_expired`, message « La date de cet événement est passée. Modifie les dates ou supprime le brouillon. »
- `PUT` avec `starts_at` et/ou `ends_at` : accepté ; la fin résultante doit être dans le futur, sinon `422` sur `ends_at` (« La date de fin de ce brouillon est passée : indique une nouvelle date de fin à venir. »). Il faut donc envoyer les deux dates ensemble.
- `POST /organizer/events/{id}/submit` sur un brouillon périmé : `409`, `code: draft_expired` (même message).
- `DELETE /organizer/events/{id}` : toujours possible pour un brouillon.
- Les autres statuts dont la fin est passée gardent le message « Cet événement est terminé. » (`409`).
