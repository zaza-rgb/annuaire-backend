<?php

use App\Http\Controllers\Api\Admin\BusinessController as AdminBusinessController;
use App\Http\Controllers\Api\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\Admin\ClaimController as AdminClaimController;
use App\Http\Controllers\Api\Admin\CountryController as AdminCountryController;
use App\Http\Controllers\Api\Admin\EventCategoryController as AdminEventCategoryController;
use App\Http\Controllers\Api\Admin\EventController as AdminEventController;
use App\Http\Controllers\Api\Admin\EventReportController as AdminEventReportController;
use App\Http\Controllers\Api\Admin\LanguageController as AdminLanguageController;
use App\Http\Controllers\Api\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\Admin\MessageReportController as AdminMessageReportController;
use App\Http\Controllers\Api\Admin\PhotoController as AdminPhotoController;
use App\Http\Controllers\Api\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Api\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Api\Admin\ReviewReportController as AdminReviewReportController;
use App\Http\Controllers\Api\Admin\StatsController as AdminStatsController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\Admin\OrganizerController as AdminOrganizerController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\EventTicketController;
use App\Http\Middleware\EnsureEventIsFree;



use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BusinessController;
use App\Http\Controllers\Api\BusinessViewController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ClaimController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\CountryController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\EventCategoryController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventConversationController;
use App\Http\Controllers\Api\EventDocumentController;
use App\Http\Controllers\Api\EventMessageController;
use App\Http\Controllers\Api\EventPhotoController;
use App\Http\Controllers\Api\EventRegistrationController;
use App\Http\Controllers\Api\EventReportController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\LanguageController;
use App\Http\Controllers\Api\MerchantProfileController;
use App\Http\Controllers\Api\MerchantStatsController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MessageReportController;
use App\Http\Controllers\Api\OpeningHourController;
use App\Http\Controllers\Api\Organizer\EventDuplicateController as OrganizerEventDuplicateController;
use App\Http\Controllers\Api\Organizer\EventRegistrationController as OrganizerRegistrationController;
use App\Http\Controllers\Api\OrganizerProfileController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\ReviewReportController;
use App\Http\Middleware\EnsureMerchantCanCreateBusiness;
use App\Http\Middleware\EnsureCanHostEvents;
use App\Http\Middleware\EnsureOrganizerCanSubmit;
use Illuminate\Support\Facades\Route;


Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1,login');
// Code reçu par e-mail : deuxième étape de la connexion (public, 10 essais par minute)
Route::post('/two-factor/challenge', [AuthController::class, 'twoFactorChallenge'])->middleware('throttle:10,1,two-factor-challenge');
// Renvoyer le code reçu par e-mail pendant la connexion (public, 10 appels par minute)
Route::post('/two-factor/resend', [AuthController::class, 'twoFactorResend'])->middleware('throttle:10,1,two-factor-resend');

// Lien de vérification de l'e-mail (public : le lien est signé). Le nom « verification.verify » est celui que Laravel utilise pour fabriquer le lien.
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->whereNumber('id')
    ->name('verification.verify');

Route::get('/languages', [LanguageController::class, 'index']);
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/event-categories', [EventCategoryController::class, 'index']);
Route::get('/countries', [CountryController::class, 'index']);
Route::get('/businesses', [BusinessController::class, 'index']);
Route::get('/businesses/{id}', [BusinessController::class, 'show']);
// Statistiques : comptage des visites et des clics « Appeler » / « Envoyer un message » (public, 60 appels par minute)
Route::post('/businesses/{id}/views', [BusinessViewController::class, 'store'])->middleware('throttle:60,1');
Route::get('/cities', [BusinessController::class, 'cities']);
Route::get('/events', [EventController::class, 'index']);
Route::get('/events/{id}', [EventController::class, 'show']);
Route::get('/events/{id}/extras', [\App\Http\Controllers\Api\EventExtrasController::class, 'show']);
// Inscription à un événement gratuit, avec ou sans compte.
Route::post('/events/{id}/registrations', [EventRegistrationController::class, 'store'])
    ->middleware([EnsureEventIsFree::class, 'throttle:6,1']);

// Lot G : billet payant par carte (Stripe), avec ou sans compte.
Route::post('/events/{id}/checkout', [PaymentController::class, 'checkout'])->middleware('throttle:6,1,checkout');
Route::post('/payments/confirm', [PaymentController::class, 'confirm'])->middleware('throttle:20,1,payment-confirm');
// Reçu PDF d'une commande payée (téléchargement et impression)
Route::get('/payments/receipt', [PaymentController::class, 'receipt'])->middleware('throttle:20,1,payment-receipt');
Route::post('/stripe/webhook', [PaymentController::class, 'webhook']);
Route::get('/events/{id}/payment-methods', [PaymentController::class, 'methods'])->whereNumber('id');
// Mobile Money (passerelle Payement)
Route::post('/payement/webhook', [PaymentController::class, 'payementWebhook'])->middleware('throttle:60,1,payement-webhook');

// Lot K : demande d'invitation (événement gratuit)
Route::post('/events/{id}/invitation-requests', [\App\Http\Controllers\Api\InvitationRequestController::class, 'store'])
    ->middleware([EnsureEventIsFree::class, 'throttle:6,1,invitation']);

// limit.pending : un organisateur en attente de validation n'a accès qu'à quelques routes (voir LimitPendingAccount)
Route::middleware(['auth:sanctum', 'limit.pending'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::patch('/me', [ProfileController::class, 'update']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Vérification de l'e-mail (renvoi, 6 par heure)
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:6,60,email-verify');

    Route::post('/conversations', [ConversationController::class, 'storeDirect']);
    Route::post('/conversations/{id}/block', [ConversationController::class, 'block']);
    Route::delete('/conversations/{id}/block', [ConversationController::class, 'unblock']);
    Route::get('/conversations/unread-count', [ConversationController::class, 'unreadCount']);
    Route::post('/events/{id}/conversations', [EventConversationController::class, 'store']);

    Route::post('/messages/{id}/report', [MessageReportController::class, 'store']);

    // Créer un événement : comptes Organisateur et Entreprise (EnsureCanHostEvents, lot H).
    // E-mail vérifié, double authentification et profil complet exigés (EnsureOrganizerCanSubmit),
    // sauf pour un brouillon ("draft": true, paramètre allow-drafts) qui ne part pas en validation
    Route::post('/events', [EventController::class, 'store'])->middleware([EnsureCanHostEvents::class, EnsureOrganizerCanSubmit::class . ':allow-drafts']);

    // Créer une fiche : un commerçant doit avoir l'e-mail vérifié et un profil complet (EnsureMerchantCanCreateBusiness) ; les autres rôles ne sont pas touchés
    Route::post('/businesses', [BusinessController::class, 'store'])->middleware(EnsureMerchantCanCreateBusiness::class);
    Route::get('/favorites', [FavoriteController::class, 'index']);
    Route::post('/businesses/{id}/favorite', [FavoriteController::class, 'store']);
    Route::delete('/businesses/{id}/favorite', [FavoriteController::class, 'destroy']);
    Route::post('/businesses/{id}/reviews', [ReviewController::class, 'store']);
    Route::post('/businesses/{id}/reports', [ReportController::class, 'store']);
    Route::post('/businesses/{id}/claims', [ClaimController::class, 'store']);
    Route::put('/businesses/{id}/opening-hours', [OpeningHourController::class, 'update']);
    Route::get('/my-businesses', [BusinessController::class, 'mine']);
    Route::put('/businesses/{id}', [BusinessController::class, 'update']);
    Route::get('/my-reviews', [ReviewController::class, 'mine']);
    // Statistiques de la fiche du commerçant connecté
    Route::get('/my-stats', [MerchantStatsController::class, 'index']);
    Route::patch('/reviews/{id}/reply', [ReviewController::class, 'reply']);
    Route::delete('/reviews/{id}/reply', [ReviewController::class, 'destroyReply']);
    // Signaler un avis publié (tout utilisateur connecté, 10 appels par minute)
    Route::post('/reviews/{id}/reports', [ReviewReportController::class, 'store'])->middleware('throttle:10,1');
    Route::post('/businesses/{id}/photos', [PhotoController::class, 'store']);
    Route::delete('/businesses/{id}/photos/{photoId}', [PhotoController::class, 'destroy']);
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::post('/businesses/{id}/conversations', [ConversationController::class, 'store']);
    Route::get('/conversations/{id}/messages', [MessageController::class, 'index']);
    Route::post('/conversations/{id}/messages', [MessageController::class, 'store'])->middleware('throttle:messages');
    Route::patch('/conversations/{id}/read', [MessageController::class, 'markAsRead']);

    // Événements : inscriptions et signalements (tout utilisateur connecté)
    Route::delete('/events/{id}/registrations', [EventRegistrationController::class, 'destroy']);
    Route::get('/my-registrations', [EventRegistrationController::class, 'index']);
    Route::post('/events/{id}/reports', [EventReportController::class, 'store']);
    Route::post('/events/{id}/broadcast', [EventMessageController::class, 'store'])->middleware([EnsureCanHostEvents::class, 'throttle:broadcast']);

    // Gestion des événements, commune aux comptes Organisateur (/organizer/events…) et Entreprise (/merchant/events…), lot H.
    // Mêmes contrôleurs : chaque action vérifie que l'événement appartient au compte connecté.
    $eventHostRoutes = function () {
        Route::get('/events', [EventController::class, 'organized']);
        // Aperçu d'un de mes événements, tous statuts, forme complète
        Route::get('/events/{id}', [EventController::class, 'organizerShow'])->whereNumber('id');
        Route::put('/events/{id}', [EventController::class, 'update']);
        // Supprimer un brouillon (409 pour les autres statuts)
        Route::delete('/events/{id}', [EventController::class, 'destroy'])->whereNumber('id');
        // Soumettre un brouillon (ou renvoyer un événement refusé) : mêmes exigences que la création directe
        Route::post('/events/{id}/submit', [EventController::class, 'submit'])->middleware(EnsureOrganizerCanSubmit::class);
        Route::patch('/events/{id}/cancel', [EventController::class, 'cancel']);
        // Galerie de l'événement : 5 photos au maximum (l'affiche passe par le champ "photo" de POST /events et PUT /events/{id})
        Route::post('/events/{id}/photos', [EventPhotoController::class, 'store'])->whereNumber('id');
        Route::delete('/events/{id}/photos/{photoId}', [EventPhotoController::class, 'destroy'])->whereNumber('id')->whereNumber('photoId');
        // Justificatifs de l'événement (disque privé) : envoi, liste, téléchargement par l'organisateur, suppression
        Route::get('/events/{id}/documents', [EventDocumentController::class, 'index'])->whereNumber('id');
        Route::post('/events/{id}/documents', [EventDocumentController::class, 'store'])->whereNumber('id');
        Route::get('/events/{id}/documents/{documentId}', [EventDocumentController::class, 'download'])->whereNumber('id')->whereNumber('documentId');
        Route::delete('/events/{id}/documents/{documentId}', [EventDocumentController::class, 'destroy'])->whereNumber('id')->whereNumber('documentId');
        // Billets d'un événement payant (lot G) : 10 types au maximum
        Route::get('/events/{id}/tickets', [EventTicketController::class, 'index'])->whereNumber('id');
        Route::post('/events/{id}/tickets', [EventTicketController::class, 'store'])->whereNumber('id');
        Route::put('/events/{id}/tickets/{ticketId}', [EventTicketController::class, 'update'])->whereNumber('id')->whereNumber('ticketId');
        Route::delete('/events/{id}/tickets/{ticketId}', [EventTicketController::class, 'destroy'])->whereNumber('id')->whereNumber('ticketId');
        Route::get('/events/{id}/registrations', [OrganizerRegistrationController::class, 'index']);
        // Lot K : demandes d'invitation
        Route::get('/events/{id}/invitations', [\App\Http\Controllers\Api\Organizer\InvitationController::class, 'index']);
        Route::get('/events/{id}/invitations/{invitationId}/passport', [\App\Http\Controllers\Api\Organizer\InvitationController::class, 'passport']);
        Route::get('/events/{id}/invitations/{invitationId}/passport-file', [\App\Http\Controllers\Api\Organizer\InvitationController::class, 'file']);
        Route::get('/events/{id}/invitations/{invitationId}/letter', [\App\Http\Controllers\Api\Organizer\InvitationController::class, 'letter']);
        Route::post('/events/{id}/invitations/{invitationId}/accept', [\App\Http\Controllers\Api\Organizer\InvitationController::class, 'accept']);
        Route::post('/events/{id}/invitations/{invitationId}/refuse', [\App\Http\Controllers\Api\Organizer\InvitationController::class, 'refuse']);
        Route::post('/events/{id}/check-in', [OrganizerRegistrationController::class, 'checkIn']);
        // Export CSV des inscrits (10 appels par minute)
        Route::get('/events/{id}/registrations/export', [OrganizerRegistrationController::class, 'export'])->whereNumber('id')->middleware('throttle:10,1');
        // Dupliquer un de mes événements en nouveau brouillon
        Route::post('/events/{id}/duplicate', [OrganizerEventDuplicateController::class, 'store'])->whereNumber('id');
    };

    // Organisateur : réservé au rôle organizer
    Route::middleware('role:organizer')->prefix('organizer')->group(function () use ($eventHostRoutes) {
        $eventHostRoutes();
        Route::get('/payouts', [\App\Http\Controllers\Api\PayoutController::class, 'mine']);
        // Profil de l'organisateur (ouvert aussi à un compte en attente : voir LimitPendingAccount)
        Route::get('/profile', [OrganizerProfileController::class, 'show']);
        Route::put('/profile', [OrganizerProfileController::class, 'update']);
    });

    // Commerçant (compte Entreprise) : réservé au rôle merchant
    Route::middleware('role:merchant')->prefix('merchant')->group(function () use ($eventHostRoutes) {
        $eventHostRoutes();
        Route::get('/payouts', [\App\Http\Controllers\Api\PayoutController::class, 'mine']);
        Route::get('/profile', [MerchantProfileController::class, 'show']);
        Route::put('/profile', [MerchantProfileController::class, 'update']);
    });

    // Administration : réservée au rôle admin
    Route::middleware('role:admin')->prefix('admin')->group(function () {
        Route::get('/businesses', [AdminBusinessController::class, 'index']);
        Route::patch('/businesses/{id}/status', [AdminBusinessController::class, 'updateStatus']);
        Route::get('/reviews', [AdminReviewController::class, 'index']);
        Route::patch('/reviews/{id}/status', [AdminReviewController::class, 'updateStatus']);
        Route::get('/review-reports', [AdminReviewReportController::class, 'index']);
        Route::patch('/review-reports/{id}', [AdminReviewReportController::class, 'update']);
        Route::get('/claims', [AdminClaimController::class, 'index']);
        Route::patch('/claims/{id}', [AdminClaimController::class, 'update']);
        Route::get('/reports', [AdminReportController::class, 'index']);
        Route::patch('/reports/{id}', [AdminReportController::class, 'update']);
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::patch('/users/{id}/status', [AdminUserController::class, 'updateStatus']);
        // Lot G : ventes et remboursements des billets payés
        Route::get('/payouts', [\App\Http\Controllers\Api\PayoutController::class, 'index']);
        Route::post('/payouts', [\App\Http\Controllers\Api\PayoutController::class, 'store']);
        Route::get('/orders', [AdminOrderController::class, 'index']);
        Route::post('/orders/{id}/refund', [AdminOrderController::class, 'refund']);
        Route::get('/photos', [AdminPhotoController::class, 'index']);
        Route::patch('/photos/{id}/status', [AdminPhotoController::class, 'updateStatus']);
        Route::get('/stats', [AdminStatsController::class, 'index']);
        Route::get('/organizers', [AdminOrganizerController::class, 'index']);
        Route::patch('/organizers/{id}/verification', [AdminOrganizerController::class, 'verification'])->whereNumber('id');
        Route::get('/categories', [AdminCategoryController::class, 'index']);
        Route::post('/categories', [AdminCategoryController::class, 'store']);
        Route::put('/categories/{id}', [AdminCategoryController::class, 'update']);
        Route::delete('/categories/{id}', [AdminCategoryController::class, 'destroy']);
        Route::post('/countries', [AdminCountryController::class, 'store']);
        Route::get('/countries', [AdminCountryController::class, 'index']);
        Route::put('/countries/{id}', [AdminCountryController::class, 'update']);
        Route::delete('/countries/{id}', [AdminCountryController::class, 'destroy']);
        Route::post('/languages', [AdminLanguageController::class, 'store']);
        Route::put('/languages/{id}', [AdminLanguageController::class, 'update']);
        Route::delete('/languages/{id}', [AdminLanguageController::class, 'destroy']);
        Route::get('/events', [AdminEventController::class, 'index']);
        // Fiche de revue et justificatifs (accès enregistré)
        Route::get('/events/{id}', [AdminEventController::class, 'show'])->whereNumber('id');
        Route::get('/events/{id}/documents/{documentId}', [AdminEventController::class, 'downloadDocument'])->whereNumber('id')->whereNumber('documentId');
        // Statut d'un justificatif : pending, verified ou rejected (motif obligatoire pour rejeter)
        Route::patch('/events/{id}/documents/{documentId}/status', [AdminEventController::class, 'updateDocumentStatus'])->whereNumber('id')->whereNumber('documentId');
        Route::patch('/events/{id}/status', [AdminEventController::class, 'updateStatus']);
        Route::post('/event-categories', [AdminEventCategoryController::class, 'store']);
        Route::put('/event-categories/{id}', [AdminEventCategoryController::class, 'update']);
        Route::delete('/event-categories/{id}', [AdminEventCategoryController::class, 'destroy']);
        Route::get('/message-reports', [AdminMessageReportController::class, 'index']);
        Route::patch('/message-reports/{id}', [AdminMessageReportController::class, 'update']);
        Route::get('/event-reports', [AdminEventReportController::class, 'index']);
        Route::patch('/event-reports/{id}', [AdminEventReportController::class, 'update']);
    });
});
