<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * "Connect Gmail" — lets a user authorize their own Gmail via Google OAuth so
 * forwards are sent from their account, with no SMTP password typed in. The
 * platform uses a single Google OAuth client (config/services.php google.*).
 */
class GmailOAuthController extends Controller
{
    private const SCOPES = 'openid email https://www.googleapis.com/auth/gmail.send';

    public function redirect(Request $request)
    {
        if (! filled(config('services.google.client_id'))) {
            return redirect()->route('channels.index')
                ->withErrors(['gmail' => 'Gmail connect is not configured yet.']);
        }

        $state = Str::random(40);
        $request->session()->put('google_oauth_state', $state);

        $params = http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => config('services.google.redirect'),
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'access_type' => 'offline',
            'include_granted_scopes' => 'true',
            'prompt' => 'consent',   // force a refresh_token every time
            'state' => $state,
        ]);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.$params);
    }

    public function callback(Request $request)
    {
        // CSRF / error guards
        if ($request->filled('error')) {
            return redirect()->route('channels.index')
                ->withErrors(['gmail' => 'Google sign-in was cancelled.']);
        }
        if (! $request->filled('code')
            || $request->input('state') !== $request->session()->pull('google_oauth_state')) {
            return redirect()->route('channels.index')
                ->withErrors(['gmail' => 'Gmail connection failed (invalid state).']);
        }

        // Exchange the code for tokens.
        $token = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $request->input('code'),
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => config('services.google.redirect'),
            'grant_type' => 'authorization_code',
        ]);

        if (! $token->successful()) {
            return redirect()->route('channels.index')
                ->withErrors(['gmail' => 'Could not complete the Gmail connection.']);
        }

        $refresh = $token->json('refresh_token');
        $access = $token->json('access_token');

        // Get the account's email address.
        $email = Http::withToken($access)
            ->get('https://www.googleapis.com/oauth2/v3/userinfo')
            ->json('email');

        if (! $email) {
            return redirect()->route('channels.index')
                ->withErrors(['gmail' => 'Could not read your Google email.']);
        }

        // One Gmail channel per address; keep the existing refresh token if Google
        // didn't return a new one.
        $channel = $request->user()->channels()
            ->where('type', 'gmail')
            ->get()
            ->first(fn ($c) => ($c->config['email'] ?? null) === $email);

        $config = ['email' => $email];
        $config['refresh_token'] = $refresh
            ?: ($channel->config['refresh_token'] ?? null);

        if (! $config['refresh_token']) {
            return redirect()->route('channels.index')
                ->withErrors(['gmail' => 'Google did not return access. Remove the app at myaccount.google.com/permissions and try again.']);
        }

        if ($channel) {
            $channel->update(['enabled' => true, 'config' => $config]);
        } else {
            $request->user()->channels()->create([
                'type' => 'gmail',
                'label' => $email,
                'enabled' => true,
                'config' => $config,
            ]);
        }

        return redirect()->route('channels.index')
            ->with('status', "Gmail connected: {$email}");
    }
}
