<?php

use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GmailOAuthController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\RuleController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route(Auth::check() ? 'dashboard' : 'login'));

Route::middleware('guest')->group(function () {
    Route::get('register', [RegisterController::class, 'show'])->name('register');
    Route::post('register', [RegisterController::class, 'register']);
    Route::get('verify', [RegisterController::class, 'showVerify'])->name('verify.show');
    Route::post('verify', [RegisterController::class, 'verify'])->name('verify');

    Route::get('login', [LoginController::class, 'show'])->name('login');
    Route::post('login', [LoginController::class, 'login']);

    Route::get('forgot-password', [PasswordResetController::class, 'showForgot'])->name('password.forgot');
    Route::post('forgot-password', [PasswordResetController::class, 'sendCode'])->name('password.email');
    Route::get('reset-password', [PasswordResetController::class, 'showReset'])->name('password.reset.show');
    Route::post('reset-password', [PasswordResetController::class, 'reset'])->name('password.reset');
});

Route::middleware('auth')->group(function () {
    Route::post('logout', [LoginController::class, 'logout'])->name('logout');

    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('inbox', [InboxController::class, 'index'])->name('inbox.index');
    Route::get('inbox/threads', [InboxController::class, 'threads'])->name('inbox.threads');
    Route::get('inbox/thread', [InboxController::class, 'thread'])->name('inbox.thread');
    Route::get('inbox/poll', [InboxController::class, 'poll'])->name('inbox.poll');
    Route::post('inbox/send', [InboxController::class, 'send'])->name('inbox.send');

    Route::get('oauth/google/redirect', [GmailOAuthController::class, 'redirect'])->name('oauth.google.redirect');
    Route::get('oauth/google/callback', [GmailOAuthController::class, 'callback'])->name('oauth.google.callback');

    Route::get('channels', [ChannelController::class, 'index'])->name('channels.index');
    Route::post('channels', [ChannelController::class, 'store'])->name('channels.store');
    Route::put('channels/{channel}', [ChannelController::class, 'update'])->name('channels.update');
    Route::delete('channels/{channel}', [ChannelController::class, 'destroy'])->name('channels.destroy');

    Route::get('rules', [RuleController::class, 'index'])->name('rules.index');
    Route::post('rules', [RuleController::class, 'store'])->name('rules.store');
    Route::put('rules/{rule}', [RuleController::class, 'update'])->name('rules.update');
    Route::delete('rules/{rule}', [RuleController::class, 'destroy'])->name('rules.destroy');

    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('users', [AdminUserController::class, 'index'])->name('users');
        Route::put('users/{user}', [AdminUserController::class, 'update'])->name('users.update');
    });
});
