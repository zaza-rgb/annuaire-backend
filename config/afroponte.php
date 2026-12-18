<?php

return [
    // Reversements : commission AfroPonte et frais d'encaissement, en pourcentage
    'commission' => env('AFROPONTE_COMMISSION', 0),
    'gateway_fees' => ['XOF' => env('PAYEMENT_FEE', 2.5)],


    // Adresse du front React : sert aux redirections après le clic sur le lien de vérification de l'e-mail.
    'frontend_url' => rtrim(env('FRONTEND_URL', 'http://localhost:5173'), '/'),

    // Code à 6 chiffres envoyé par e-mail à chaque connexion des commerçants et des organisateurs
    // Mettre TWO_FACTOR_EMAIL_ENABLED=false dans le .env tant que l'envoi des e-mails n'est pas configuré en production.
    'two_factor_email_enabled' => filter_var(env('TWO_FACTOR_EMAIL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    // Même code pour l'administrateur. À activer seulement si son compte a une vraie adresse e-mail.
    'two_factor_email_admin' => filter_var(env('TWO_FACTOR_EMAIL_ADMIN', false), FILTER_VALIDATE_BOOLEAN),

];
