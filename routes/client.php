<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\Client\FormController;
use App\Http\Controllers\Client\LoginController;
use App\Http\Controllers\Client\PaymentController;
use App\Http\Controllers\Client\AdminController;
use App\Http\Controllers\Client\BlogController;
use App\Http\Controllers\Client\BulkUpdateController;
use App\Http\Controllers\Client\ContactController;
use App\Http\Middleware\EnsureAdmin;

Route::get('/test', function () {
    return response()->json([
        'success' => true,
        'message' => 'API working fines!',
    ]);
});

// Membership pricing catalogue (base prices + current promotional discount)
Route::get('/membership/pricing', [MembershipController::class, 'showPricing']);

Route::post('/membership-signup', [MembershipController::class, 'signup']);

// Payments. Amounts are always worked out on the server from the plan or the
// DRF record - never taken from the request - and each visitor (IP) is limited
// to 20 requests a minute, so bots cannot use them for card testing.
// (The old open POST /payments/order, which charged whatever amount was sent,
// was removed after card-testing attempts at Rs 211 in December 2026.)
Route::middleware('throttle:20,1')->group(function () {
    Route::post('/membership-signup/order', [MembershipController::class, 'signupOrder']);
    Route::post('/membership-signup/confirm', [MembershipController::class, 'confirmPayment']);
    Route::post('/ainet2020drf/payment/order', [FormController::class, 'createDrfOrder']);
    Route::post('/ainet2020drf/payment/confirm', [FormController::class, 'confirmDrfPayment']);
});

Route::get('eventValidationHandle', [PaymentController::class, 'eventValidationHandle']);
Route::post('/ainet2025ppf', [FormController::class, 'storePpfs']);
Route::post('/ainet2020drf',[FormController::class, 'storeDrfs']);
Route::get('/ainet2020drf/check',[FormController::class, 'getDrfByEmail']);
Route::post('/check-user', [FormController::class, 'checkUserExists']);
Route::post('/validate-membership-discount', [FormController::class, 'validateMembershipForDiscount']);

// Public website endpoints
Route::get('/banners', [AdminController::class, 'getWebsiteBanners']);
Route::get('/conference', [AdminController::class, 'getWebsiteConference']);
Route::get('/webinar', [AdminController::class, 'getWebsiteWebinar']);
Route::get('/events', [AdminController::class, 'getWebsiteEvents']);
Route::get('/partners', [AdminController::class, 'getWebsitePartners']);
Route::get('/sponsors', [AdminController::class, 'getWebsiteSponsors']);
Route::get('/galleries', [AdminController::class, 'getWebsiteGalleries']);
Route::get('/news', [AdminController::class, 'getWebsiteNews']);
Route::get('/highlights', [AdminController::class, 'getWebsiteHighlights']);
Route::get('/blogs', [BlogController::class, 'websiteIndex']);
Route::get('/blogs/{slug}', [BlogController::class, 'websiteShow']);
Route::post('/newsletter/subscribe', [AdminController::class, 'subscribeNewsletter'])->middleware('throttle:5,1');
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:5,1');
Route::post('/feedback', [AdminController::class, 'submitFeedback']);

// Admin authentication routes
Route::prefix('admin')->group(function () {
    Route::post('/login', [AdminController::class, 'login']);
    
    Route::middleware(['auth:api', EnsureAdmin::class])->group(function () {
        Route::post('/logout', [AdminController::class, 'logout']);
        Route::get('/profile', [AdminController::class, 'profile']);
        Route::post('/refresh-token', [AdminController::class, 'refreshToken']);
        
        // DRF CRUD operations
        Route::get('/drf', [AdminController::class, 'getDrfList']);
        Route::get('/drf/export', [AdminController::class, 'exportDrf']);
        Route::get('/drf/stats', [AdminController::class, 'getDrfStats']);
        Route::get('/drf/{id}', [AdminController::class, 'getDrf']);
        Route::put('/drf/{id}', [AdminController::class, 'updateDrf']);
        Route::delete('/drf/{id}', [AdminController::class, 'deleteDrf']);
        Route::post('/drf/bulk', [AdminController::class, 'bulkDeleteDrf']);
        
        // PPF CRUD operations
        Route::get('/ppf', [AdminController::class, 'getPpfList']);
        Route::get('/ppf/export', [AdminController::class, 'exportPpf']);
        Route::get('/ppf/stats', [AdminController::class, 'getPpfStats']);
        Route::get('/ppf/{id}', [AdminController::class, 'getPpf']);
        Route::put('/ppf/{id}', [AdminController::class, 'updatePpf']);
        Route::delete('/ppf/{id}', [AdminController::class, 'deletePpf']);
        Route::post('/ppf/bulk', [AdminController::class, 'bulkDeletePpf']);
        
        // User CRUD operations
        Route::get('/users', [AdminController::class, 'getUserList']);
        Route::get('/users/stats', [AdminController::class, 'getUserStats']);
        Route::post('/users', [AdminController::class, 'createUser']);
        Route::post('/users/bulk-update-member-date', [BulkUpdateController::class, 'bulkUpdateMemberDate']);
        Route::delete('/users/bulk', [AdminController::class, 'bulkDeleteUser']);
        // Specific routes must come before parameterized routes
        Route::delete('/users/{id}/force', [AdminController::class, 'forceDeleteUser']);
        Route::post('/users/{id}/restore', [AdminController::class, 'restoreUser']);
        Route::post('/users/{id}/login-as', [AdminController::class, 'loginAsUser']);
        Route::get('/users/{id}', [AdminController::class, 'getUser']);
        Route::put('/users/{id}', [AdminController::class, 'updateUser']);
        Route::delete('/users/{id}', [AdminController::class, 'deleteUser']);
        
        // Admin users (role_id = 1)
        Route::get('/admin-users', [AdminController::class, 'getAdminUsers']);
        Route::get('/admin-users/list', [AdminController::class, 'getAdminUsersList']);
        
        // AINET Adda posts (updates are sent as POST with _method=PUT, see the portal's blogAPI)
        Route::get('/blogs', [BlogController::class, 'index']);
        Route::post('/blogs', [BlogController::class, 'store']);
        Route::post('/blogs/import', [BlogController::class, 'import']);
        Route::post('/blogs/upload-image', [BlogController::class, 'uploadImage']);
        Route::delete('/blogs/bulk', [BlogController::class, 'bulkDestroy']);
        Route::get('/blogs/{id}', [BlogController::class, 'show'])->whereNumber('id');
        Route::put('/blogs/{id}', [BlogController::class, 'update'])->whereNumber('id');
        Route::delete('/blogs/{id}', [BlogController::class, 'destroy'])->whereNumber('id');

        // Banner CRUD operations
        Route::get('/banners', [AdminController::class, 'getBannerList']);
        Route::post('/banners', [AdminController::class, 'createBanner']);
        Route::get('/banners/{id}', [AdminController::class, 'getBanner']);
        Route::put('/banners/{id}', [AdminController::class, 'updateBanner']);
        Route::delete('/banners/bulk', [AdminController::class, 'bulkDeleteBanner']);
        Route::delete('/banners/{id}', [AdminController::class, 'deleteBanner']);

        // Event CRUD operations
        Route::get('/events', [AdminController::class, 'getEventList']);
        Route::post('/events', [AdminController::class, 'createEvent']);
        Route::get('/events/{id}', [AdminController::class, 'getEvent']);
        Route::put('/events/{id}', [AdminController::class, 'updateEvent']);
        Route::delete('/events/bulk', [AdminController::class, 'bulkDeleteEvent']);
        Route::delete('/events/{id}', [AdminController::class, 'deleteEvent']);

        // Partner CRUD operations
        Route::get('/partners', [AdminController::class, 'getPartnerList']);
        Route::post('/partners', [AdminController::class, 'createPartner']);
        Route::get('/partners/{id}', [AdminController::class, 'getPartner']);
        Route::put('/partners/{id}', [AdminController::class, 'updatePartner']);
        Route::delete('/partners/bulk', [AdminController::class, 'bulkDeletePartner']);
        Route::delete('/partners/{id}', [AdminController::class, 'deletePartner']);

        // Sponsor CRUD operations
        Route::get('/sponsors', [AdminController::class, 'getSponsorList']);
        Route::post('/sponsors', [AdminController::class, 'createSponsor']);
        Route::get('/sponsors/{id}', [AdminController::class, 'getSponsor']);
        Route::put('/sponsors/{id}', [AdminController::class, 'updateSponsor']);
        Route::delete('/sponsors/bulk', [AdminController::class, 'bulkDeleteSponsor']);
        Route::delete('/sponsors/{id}', [AdminController::class, 'deleteSponsor']);

        // Gallery CRUD operations
        Route::get('/galleries', [AdminController::class, 'getGalleryList']);
        Route::post('/galleries', [AdminController::class, 'createGallery']);
        Route::get('/galleries/{id}', [AdminController::class, 'getGallery']);
        Route::put('/galleries/{id}', [AdminController::class, 'updateGallery']);
        Route::delete('/galleries/bulk', [AdminController::class, 'bulkDeleteGallery']);
        Route::delete('/galleries/{id}', [AdminController::class, 'deleteGallery']);

        // Newsletter CRUD operations
        Route::get('/newsletters', [AdminController::class, 'getNewsletterList']);
        Route::get('/newsletters/{id}', [AdminController::class, 'getNewsletterSubscription']);
        Route::delete('/newsletters/bulk', [AdminController::class, 'bulkDeleteNewsletter']);
        Route::delete('/newsletters/{id}', [AdminController::class, 'deleteNewsletter']);

        // News CRUD operations (AINET In News)
        Route::get('/news', [AdminController::class, 'getNewsList']);
        Route::post('/news', [AdminController::class, 'createNews']);
        Route::get('/news/{id}', [AdminController::class, 'getNews']);
        Route::put('/news/{id}', [AdminController::class, 'updateNews']);
        Route::delete('/news/bulk', [AdminController::class, 'bulkDeleteNews']);
        Route::delete('/news/{id}', [AdminController::class, 'deleteNews']);
        
        // Membership CRUD operations
        Route::get('/memberships', [AdminController::class, 'getMembershipList']);
        Route::get('/memberships/export', [AdminController::class, 'exportMembership']);
        Route::get('/memberships/trashed', [AdminController::class, 'getTrashedMemberships']);
        Route::get('/memberships/{id}', [AdminController::class, 'getMembership']);
        Route::put('/memberships/{id}', [AdminController::class, 'updateMembership']);
        Route::delete('/memberships/{id}', [AdminController::class, 'deleteMembership']);
        Route::post('/memberships/bulk', [AdminController::class, 'bulkDeleteMembership']);
        Route::post('/memberships/{id}/restore', [AdminController::class, 'restoreMembership']);
        
        // Highlights CRUD operations
        Route::get('/highlights', [AdminController::class, 'getHighlights']);
        Route::post('/highlights', [AdminController::class, 'createHighlight']);
        Route::get('/highlights/{id}', [AdminController::class, 'getHighlight']);
        Route::put('/highlights/{id}', [AdminController::class, 'updateHighlight']);
        Route::delete('/highlights/{id}', [AdminController::class, 'deleteHighlight']);

        // Contact Us messages
        Route::get('/contact-messages', [ContactController::class, 'index']);
        Route::delete('/contact-messages/bulk', [ContactController::class, 'bulkDestroy']);
        Route::get('/contact-messages/{id}', [ContactController::class, 'show'])->whereNumber('id');
        Route::put('/contact-messages/{id}', [ContactController::class, 'update'])->whereNumber('id');
        Route::delete('/contact-messages/{id}', [ContactController::class, 'destroy'])->whereNumber('id');

        // Feedback CRUD operations
        Route::get('/feedback', [AdminController::class, 'getFeedbackList']);
        Route::get('/feedback/{id}', [AdminController::class, 'getFeedback']);
    });
});

// Client authentication routes
Route::post('/auth/login', [LoginController::class, 'login'])->name('login');
Route::post('/auth/forgot-password', [LoginController::class, 'forgotPassword'])->name('password.forgot');
Route::post('/auth/reset-password', [LoginController::class, 'resetPassword'])->name('password.reset');
Route::middleware('auth:api')->group(function () {
    Route::get('/auth/profile', [LoginController::class, 'profile']);
    Route::post('/auth/{id}/profile', [LoginController::class, 'updateProfile']);
    Route::post('/auth/membership/renew/order', [MembershipController::class, 'renewalOrder']);
    Route::post('/auth/membership/renew/confirm', [MembershipController::class, 'confirmRenewal']);
});
