<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomSectionController;
use App\Http\Controllers\InquiryController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PublicInquiryController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'loginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1')->name('login.store');
    Route::get('/register', [AuthController::class, 'registerForm'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.store');
});

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');
Route::get('/s/{slug}/images/{evidence}', [ProjectController::class, 'publishedImage'])->name('public.images');
Route::post('/s/{slug}/inquiries', [PublicInquiryController::class, 'store'])->middleware('throttle:5,1')->name('public.inquiries.store');
Route::get('/s/{slug}', [ProjectController::class, 'publishedSite'])->name('public');

Route::middleware('auth')->group(function () {
    Route::get('/', [ProjectController::class, 'dashboard'])->name('dashboard');
    Route::get('/projects/create', [ProjectController::class, 'create'])->name('projects.create');
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::post('/projects/{project}/questions/{questionId}/start', [ProjectController::class, 'startQuestion'])->name('projects.questions.start');
    Route::post('/projects/{project}/questions/{questionId}/resolve', [ProjectController::class, 'resolveQuestion'])->name('projects.questions.resolve');
    Route::get('/projects/{project}/inquiries', [InquiryController::class, 'index'])->name('projects.inquiries');
    Route::patch('/projects/{project}/inquiries/{inquiry}', [InquiryController::class, 'markRead'])->name('projects.inquiries.read');
    Route::delete('/projects/{project}/inquiries/{inquiry}', [InquiryController::class, 'destroy'])->name('projects.inquiries.destroy');
    Route::get('/projects/{project}/preview', [ProjectController::class, 'preview'])->name('projects.preview');
    Route::get('/projects/{project}/images/{evidence}', [ProjectController::class, 'projectImage'])->name('projects.images.show');
    Route::get('/projects/{project}/files/{evidence}', [ProjectController::class, 'projectFile'])->name('projects.files.show');
    Route::post('/projects/{project}/images', [ProjectController::class, 'uploadImages'])->name('projects.images.store');
    Route::post('/projects/{project}/stock-images/regenerate', [ProjectController::class, 'regenerateStockImages'])->name('projects.stock-images.regenerate');
    Route::put('/projects/{project}/images/{evidence}', [ProjectController::class, 'updateImage'])->name('projects.images.update');
    Route::delete('/projects/{project}/images/{evidence}', [ProjectController::class, 'deleteImage'])->name('projects.images.destroy');
    Route::put('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::post('/projects/{project}/research', [ProjectController::class, 'research'])->name('projects.research');
    Route::post('/projects/{project}/confirm', [ProjectController::class, 'confirm'])->name('projects.confirm');
    Route::post('/projects/{project}/facts/{fact}', [ProjectController::class, 'reviewFact'])->name('projects.facts.review');
    Route::post('/projects/{project}/generate', [ProjectController::class, 'generate'])->name('projects.generate');
    Route::put('/projects/{project}/section', [ProjectController::class, 'editSection'])->name('projects.edit-section');
    Route::put('/projects/{project}/sections', [ProjectController::class, 'updateSections'])->name('projects.sections');
    Route::put('/projects/{project}/services', [ProjectController::class, 'updateServices'])->name('projects.services');
    Route::post('/projects/{project}/sections/custom', [CustomSectionController::class, 'store'])->name('projects.custom-sections.store');
    Route::put('/projects/{project}/sections/custom/{sectionId}', [CustomSectionController::class, 'update'])->name('projects.custom-sections.update');
    Route::post('/projects/{project}/sections/custom/{sectionId}/duplicate', [CustomSectionController::class, 'duplicate'])->name('projects.custom-sections.duplicate');
    Route::delete('/projects/{project}/sections/custom/{sectionId}', [CustomSectionController::class, 'destroy'])->name('projects.custom-sections.destroy');
    Route::put('/projects/{project}/theme', [ProjectController::class, 'updateTheme'])->name('projects.theme');
    Route::post('/projects/{project}/revisions/{revision}/restore', [ProjectController::class, 'restoreRevision'])->name('projects.revisions.restore');
    Route::post('/projects/{project}/regenerate', [ProjectController::class, 'regenerate'])->name('projects.regenerate');
    Route::post('/projects/{project}/publish', [ProjectController::class, 'publish'])->middleware('throttle:10,1')->name('projects.publish');
    Route::post('/projects/{project}/unpublish', [ProjectController::class, 'unpublish'])->middleware('throttle:10,1')->name('projects.unpublish');
});
