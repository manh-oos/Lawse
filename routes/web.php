<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\SourceController;
use Illuminate\Support\Facades\Route;

// The legal assistant is the front door.
Route::get('/', [ChatController::class, 'index'])->name('chat.show');
Route::post('/chat', [ChatController::class, 'store'])->name('chat.store');

// Sidebar actions: start a new thread, switch threads, delete one.
Route::match(['get', 'post'], '/conversations/new', [ChatController::class, 'new'])->name('chat.new');
Route::match(['get', 'post'], '/conversations/{conversation}/switch', [ChatController::class, 'switch'])->name('chat.switch');
Route::delete('/conversations/{conversation}', [ChatController::class, 'destroy'])->name('chat.destroy');

// Legal sources (evidence cards link here).
Route::get('/sources', [SourceController::class, 'index'])->name('sources.index');
Route::get('/sources/{document}', [SourceController::class, 'show'])->whereNumber('document')->name('sources.show');
