## 64. Modération des événements (à compléter après les tests)

`PATCH /api/v1/admin/events/{id}/status` : `{ "status": "...", "reason": "..." }` (`reason` : 2 000 caractères au plus, enregistré dans `moderation_reason`)

| Statut actuel | Statuts permis |
|---|---|
| pending | approved, rejected, complement_requested |
| approved | unpublished |
| unpublished | approved |

Motif obligatoire pour rejected, complement_requested, unpublished. Un événement terminé ne peut plus être validé ni republié.

Pointage : `409 check_in_not_allowed` si l'événement est cancelled, rejected ou unpublished.

`GET /api/v1/admin/events/{id}` : `event`, `organizer` (avec `profile`), `documents`, `history`.

`GET /api/v1/admin/events/{id}/documents/{documentId}` : téléchargement, chaque accès est journalisé (`document_viewed`).

`GET /api/v1/admin/organizers` : liste paginée (`profile_complete`, `verified`).

`PATCH /api/v1/admin/organizers/{id}/verification` : `{ "verified": true }` ; `409 profile_incomplete` si le profil est incomplet.

`GET /api/v1/admin/stats` : `events.complement_requested`, `events.unpublished`, `organizers_verified`.
