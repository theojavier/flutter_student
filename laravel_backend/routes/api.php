<?php

use App\Http\Controllers\FirebaseFunctionController;
use App\Http\Controllers\Functions\ExamFunctionsController;
use App\Http\Controllers\PrivateMediaController;
use App\Http\Controllers\StudentPortalController;
use App\Http\Middleware\AuthenticateApiToken;
use Illuminate\Support\Facades\Route;

Route::middleware(AuthenticateApiToken::class)->post('/functions/{name}', [FirebaseFunctionController::class, 'invoke'])
    ->where('name', '[A-Za-z][A-Za-z0-9_]*');

Route::middleware(AuthenticateApiToken::class)->prefix('student')->group(function (): void {
    Route::get('/profile', [StudentPortalController::class, 'profile']);
    Route::get('/classes', [StudentPortalController::class, 'classes']);
    Route::get('/dashboard', [StudentPortalController::class, 'dashboard']);
    Route::get('/notifications', [StudentPortalController::class, 'notifications']);
    Route::post('/notifications/read-all', [StudentPortalController::class, 'markAllNotificationsRead']);
    Route::post('/notifications/{notificationId}/read', [StudentPortalController::class, 'markNotificationRead'])
        ->where('notificationId', '[^/]+');
    Route::get('/classes/{classId}', [StudentPortalController::class, 'classDetails'])
        ->where('classId', '[^/]+');
    Route::get('/exams/{examId}', [StudentPortalController::class, 'examDetails'])
        ->where('examId', '[^/]+');
});

Route::middleware(AuthenticateApiToken::class)->get('/media/profile-images/{uid}', [
    PrivateMediaController::class,
    'profileImage',
])->where('uid', '[A-Za-z0-9._-]{1,128}');

Route::middleware(AuthenticateApiToken::class)->get('/face-reference', [
    PrivateMediaController::class,
    'getFaceReference',
]);

Route::middleware(AuthenticateApiToken::class)->post('/face-reference', [
    PrivateMediaController::class,
    'saveFaceReference',
]);

Route::middleware(AuthenticateApiToken::class)->match(['post', 'put'], '/uploads/{path}', [
    FirebaseFunctionController::class,
    'upload',
])->where('path', '.*');

Route::middleware(AuthenticateApiToken::class)->get('/uploads/{path}', [
    FirebaseFunctionController::class,
    'download',
])->where('path', '.*');

Route::middleware(AuthenticateApiToken::class)->post('/exams/{examId}/start', [
    ExamFunctionsController::class,
    'startExam',
])->where('examId', '[^/]+');

Route::middleware(AuthenticateApiToken::class)->post('/exams/{examId}/answers', [
    ExamFunctionsController::class,
    'saveAnswer',
])->where('examId', '[^/]+');

Route::middleware(AuthenticateApiToken::class)->post('/exams/{examId}/advance', [
    ExamFunctionsController::class,
    'advanceQuestion',
])->where('examId', '[^/]+');
