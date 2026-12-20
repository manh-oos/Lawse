<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Simple administrative gate for the Lawse admin area.
 *
 * The foundation stage intentionally avoids a full auth stack. A single
 * credential pair (email + password) is stored in the environment and
 * verified once per session. Once verified, a signed session entry
 * marks the user as an administrator for the remainder of the session.
 *
 * Replace with proper user/role authentication (or a package such as
 * Bouncer/Filament auth) when the platform moves beyond the foundation.
 */
class EnsureAdminAccess
{
    /**
     * Session key that marks the current visitor as an authenticated admin.
     */
    const SESSION_FLAG = 'lawse_admin_authenticated';

    /**
     * The session key that stores the verified admin's e-mail, used to
     * keep the login form populated.
     */
    const SESSION_EMAIL = 'lawse_admin_email';

    /**
     * The session key that stores the verified admin's password for
     * the remainder of the session (plain, in-session only — never
     * stored on disk, never sent to the client).
     */
    const SESSION_PASSWORD = 'lawse_admin_password';

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $verified = $request->session()->get(self::SESSION_FLAG);

        // Re-verify the stored credentials against the current environment
        // values. This ensures an admin whose credentials were rotated in
        // .env is immediately logged out without a session clear.
        if ($verified !== true || ! $this->credentialsMatch($request)) {
            $verified = false;
        }

        if ($verified) {
            $request->session()->put(self::SESSION_FLAG, true);
            return $next($request);
        }

        // Not verified: attempt to verify now from the request itself.
        $email    = $request->input('admin_email', $request->session()->get(self::SESSION_EMAIL));
        $password = $request->input('admin_password', $request->session()->get(self::SESSION_PASSWORD));

        if (is_string($email) && is_string($password) && $this->matches($email, $password)) {
            $request->session()->put(self::SESSION_FLAG, true);
            $request->session()->put(self::SESSION_EMAIL, $email);
            $request->session()->put(self::SESSION_PASSWORD, $password);

            return $next($request);
        }

        // Not authorized. Send the requestor back with a login form.
        $showEmail = $request->expectsJson()
            ? false
            : (is_string($email) && $email !== '');

        return response()
            ->view('admin.login', [
                'email' => $email ?? '',
                'error' => 'Please enter the administrator credentials for this environment.',
            ], 401);
    }

    /**
     * Whether the stored session credentials still match the environment.
     */
    protected function credentialsMatch(Request $request): bool
    {
        $email    = $request->session()->get(self::SESSION_EMAIL);
        $password = $request->session()->get(self::SESSION_PASSWORD);

        if (! is_string($email) || ! is_string($password)) {
            return false;
        }

        return $this->matches($email, $password);
    }

    /**
     * Verify a candidate credential pair against the environment.
     */
    protected function matches(string $email, string $password): bool
    {
        $expectedEmail    = config('lawse.admin_email', '');
        $expectedPassword = config('lawse.admin_password', '');

        if (! filled($expectedEmail) || ! filled($expectedPassword)) {
            // If the environment does not define credentials, deny access.
            return false;
        }

        return hash_equals($expectedEmail, $email)
            && hash_equals($expectedPassword, $password);
    }

    /**
     * Clear the admin session flags (exposed for a /logout route).
     */
    public static function forget(Request $request): void
    {
        $request->session()->forget([
            self::SESSION_FLAG,
            self::SESSION_EMAIL,
            self::SESSION_PASSWORD,
        ]);
    }
}
