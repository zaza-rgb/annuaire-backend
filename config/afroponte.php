<?php

return [

    // Nom affiché dans l'application Google Authenticator.
    'app_name' => 'AfroPonte',

    // Adresse du front React : sert aux redirections après le clic sur le lien de vérification de l'e-mail.
    'frontend_url' => rtrim(env('FRONTEND_URL', 'http://localhost:5173'), '/'),

    // Code à 6 chiffres envoyé par e-mail à chaque connexion des commerçants et des organisateurs
    // (double authentification par défaut). Google Authenticator le remplace pour ceux qui l'activent.
    // Mettre TWO_FACTOR_EMAIL_ENABLED=false dans le .env tant que l'envoi des e-mails n'est pas configuré en production.
    'two_factor_email_enabled' => filter_var(env('TWO_FACTOR_EMAIL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

];
