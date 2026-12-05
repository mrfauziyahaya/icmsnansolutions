<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LookupController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\WhatsAppNotificationController;
use App\Http\Controllers\QuoteRequestController;
use App\Http\Controllers\PaymentController;

// Public landing page. reniu.my gets its own Reniu-branded landing; every other
// site (nansolutions) gets the default one.
Route::get('/', fn () => view(site()->key() === 'reniu' ? 'reniu-landing' : 'landing'))->name('landing');

// Legal pages (Terms & Conditions sub-pages)
Route::view('/privacy-policy', 'legal.privacy-policy')->name('legal.privacy');
Route::view('/cancellation-refund-policy', 'legal.cancellation-refund')->name('legal.refund');
Route::view('/service-delivery-policy', 'legal.service-delivery')->name('legal.delivery');

// Public contact form
Route::post('/hubungi', [\App\Http\Controllers\ContactController::class, 'store'])->name('contact.store');

// Public policy lookup — no auth required
Route::get('/lookup', [LookupController::class, 'index'])->middleware('throttle:10,1')->name('lookup');
Route::get('/lookup/document/{client}', [LookupController::class, 'document'])->middleware(['signed', 'throttle:20,1'])->name('lookup.document');

// Public quote request form — no auth required
Route::get('/quote-request', [QuoteRequestController::class, 'create'])->name('quote.create');
Route::post('/quote-request', [QuoteRequestController::class, 'store'])->name('quote.store');
Route::get('/quote-request/success', [QuoteRequestController::class, 'success'])->name('quote.success');

// Public blog (nansolutions only — reniu's route allowlist omits these)
Route::get('/blog', [\App\Http\Controllers\BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{post:slug}', [\App\Http\Controllers\BlogController::class, 'show'])->name('blog.show');

// Public payment checkout — no auth required
Route::get('/pay', [PaymentController::class, 'create'])->name('pay.create');
Route::post('/pay', [PaymentController::class, 'store'])->name('pay.store');
Route::get('/pay/handoff/{reference}', [PaymentController::class, 'handoff'])->middleware('signed:relative')->name('pay.handoff');
Route::get('/pay/success', [PaymentController::class, 'success'])->name('pay.success');
Route::get('/pay/failed', [PaymentController::class, 'failed'])->name('pay.failed');

// Gateway webhook — CSRF-exempt (see bootstrap/app.php); verified inside the driver
Route::post('/webhooks/payments/{gateway}', [PaymentController::class, 'webhook'])->name('pay.webhook');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Client Management Routes
    Route::get('/clients/expiring', [ClientController::class, 'expiring'])->name('clients.expiring');
    Route::patch('/clients/{client}/renew', [ClientController::class, 'renew'])->name('clients.renew');
    Route::get('clients/{client}/document', [ClientController::class, 'document'])->name('clients.document');
    Route::delete('clients/{client}/document', [ClientController::class, 'deleteDocument'])->name('clients.delete-document');
    Route::get('/clients/download', [ClientController::class, 'download'])->name('clients.download');
    Route::resource('clients', ClientController::class);

    // Invoices
    Route::get('/invoices/{invoice}/download', [InvoiceController::class, 'download'])->name('invoices.download');

    // WhatsApp Notifications Log
    Route::get('/whatsapp-notifications', [WhatsAppNotificationController::class, 'index'])->name('whatsapp.index');

    // Payments
    Route::get('/payments', [PaymentController::class, 'index'])->name('payments.index');
    Route::get('/payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');

    // Quote Templates (admin comparison quote builder)
    Route::resource('quote-templates', \App\Http\Controllers\QuoteTemplateController::class)
        ->except(['show'])->parameters(['quote-templates' => 'quoteTemplate']);
    Route::get('/quote-templates/{quoteTemplate}/pdf', [\App\Http\Controllers\QuoteTemplateController::class, 'pdf'])->name('quote-templates.pdf');
    Route::get('/quote-templates/{quoteTemplate}', [\App\Http\Controllers\QuoteTemplateController::class, 'show'])->name('quote-templates.show');

    // Blog (admin)
    Route::get('/blog-posts', [\App\Http\Controllers\BlogPostController::class, 'index'])->name('blog-posts.index');
    Route::get('/blog-posts/create', [\App\Http\Controllers\BlogPostController::class, 'create'])->name('blog-posts.create');
    Route::post('/blog-posts', [\App\Http\Controllers\BlogPostController::class, 'store'])->name('blog-posts.store');
    Route::get('/blog-posts/{blogPost:id}/edit', [\App\Http\Controllers\BlogPostController::class, 'edit'])->name('blog-posts.edit');
    Route::put('/blog-posts/{blogPost:id}', [\App\Http\Controllers\BlogPostController::class, 'update'])->name('blog-posts.update');
    Route::delete('/blog-posts/{blogPost:id}', [\App\Http\Controllers\BlogPostController::class, 'destroy'])->name('blog-posts.destroy');
    Route::post('/blog-attachments', [\App\Http\Controllers\BlogPostController::class, 'attachment'])->name('blog-posts.attachment');

    Route::get('/blog-categories', [\App\Http\Controllers\BlogCategoryController::class, 'index'])->name('blog-categories.index');
    Route::post('/blog-categories', [\App\Http\Controllers\BlogCategoryController::class, 'store'])->name('blog-categories.store');
    Route::delete('/blog-categories/{blogCategory}', [\App\Http\Controllers\BlogCategoryController::class, 'destroy'])->name('blog-categories.destroy');

    // Contact messages (Mesej Hubungi)
    Route::get('/contact-messages', [\App\Http\Controllers\ContactController::class, 'index'])->name('contact.index');
    Route::patch('/contact-messages/{contactMessage}/toggle-read', [\App\Http\Controllers\ContactController::class, 'toggleRead'])->name('contact.toggle-read');
    Route::delete('/contact-messages/{contactMessage}', [\App\Http\Controllers\ContactController::class, 'destroy'])->name('contact.destroy');

    // Quote Requests (Request Sebut Harga)
    Route::get('/quote-requests', [QuoteRequestController::class, 'index'])->name('quote-requests.index');
    Route::get('/quote-requests/{quoteRequest}', [QuoteRequestController::class, 'show'])->name('quote-requests.show');
    Route::patch('/quote-requests/{quoteRequest}/toggle-read', [QuoteRequestController::class, 'toggleRead'])->name('quote-requests.toggle-read');
    Route::delete('/quote-requests/{quoteRequest}', [QuoteRequestController::class, 'destroy'])->name('quote-requests.destroy');

    // Settings
    Route::get('/settings', [SettingController::class, 'edit'])->name('settings.edit');
    Route::patch('/settings', [SettingController::class, 'update'])->name('settings.update');
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
