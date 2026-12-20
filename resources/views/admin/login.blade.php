@extends('layouts.app')

@section('title', 'Administrator sign-in')

@section('content')
    <div class="lawse-container lawse-container--narrow">
        <div class="admin-login">
            <h1 class="lawse-h2">Administrator sign-in</h1>
            <p class="lawse-lead">
                This area is restricted. Enter the administrator credentials for this environment.
            </p>

            @if ($error ?? null)
                <div class="alert alert--error">{{ $error }}</div>
            @endif

            <form method="post" action="{{ route('admin.documents.login') }}" class="admin-login__form">
                @csrf

                <div class="field">
                    <label for="admin-email">Email</label>
                    <input type="email" id="admin-email" name="admin_email"
                           value="{{ $email ?? '' }}" autocomplete="email" required>
                </div>

                <div class="field">
                    <label for="admin-password">Password</label>
                    <input type="password" id="admin-password" name="admin_password"
                           autocomplete="current-password" required>
                </div>

                <button type="submit" class="btn btn--primary">Sign in</button>
            </form>
        </div>
    </div>
@endsection
