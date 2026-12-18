<?php

return [
    // true : l'e-mail doit être confirmé par lien avant de soumettre un événement ou de créer une fiche.
    'require_email' => (bool) env('REQUIRE_EMAIL_VERIFICATION', false),
];
