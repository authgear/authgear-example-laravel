<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GenericProvider;

class OAuthController extends Controller
{
    public function __construct(private GenericProvider $provider)
    {
    }

    public function startAuthorization(Request $request): RedirectResponse
    {
        $authorizationUrl = $this->provider->getAuthorizationUrl([
            'scope' => config('authgear.scopes'),
        ]);

        // Persist the state value to validate it on the callback (CSRF protection).
        $request->session()->put('oauth2state', $this->provider->getState());

        return redirect()->away($authorizationUrl);
    }

    public function handleRedirect(Request $request): RedirectResponse
    {
        $state = $request->query('state');
        $expectedState = $request->session()->pull('oauth2state');

        if (empty($state) || ! is_string($expectedState) || ! hash_equals($expectedState, $state)) {
            return redirect('/')->withErrors(['oauth' => 'Invalid OAuth state. Please try logging in again.']);
        }

        $code = $request->query('code');
        if (empty($code)) {
            return redirect('/')->withErrors(['oauth' => 'Authorization code missing.']);
        }

        try {
            $accessToken = $this->provider->getAccessToken('authorization_code', [
                'code' => $code,
            ]);
        } catch (IdentityProviderException $e) {
            report($e);

            return redirect('/')->withErrors(['oauth' => 'Failed to obtain an access token from Authgear.']);
        }

        $userInfo = $this->provider->getResourceOwner($accessToken)->toArray();

        $user = $this->findOrCreateUser($userInfo);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Also end the Authgear session so the user is fully signed out.
        $endSession = config('authgear.end_session_endpoint');
        if (! empty($endSession) && $endSession !== '/oauth2/end_session') {
            return redirect()->away($endSession);
        }

        return redirect('/');
    }

    private function findOrCreateUser(array $userInfo): User
    {
        // Match on the stable Authgear subject identifier, never on email alone.
        $user = User::query()->where('oauth_uid', $userInfo['sub'])->first();

        if ($user) {
            return $user;
        }

        // Link to an existing local account by email ONLY when Authgear reports
        // the email as verified. Linking on an unverified email would allow
        // account takeover.
        if (! empty($userInfo['email']) && ($userInfo['email_verified'] ?? false) === true) {
            $existing = User::query()->where('email', $userInfo['email'])->first();

            if ($existing) {
                $existing->oauth_uid = $userInfo['sub'];
                $existing->save();

                return $existing;
            }
        }

        return User::create([
            'name' => $userInfo['email'] ?? $userInfo['sub'],
            'email' => $userInfo['email'] ?? null,
            'oauth_uid' => $userInfo['sub'],
            'password' => Hash::make(Str::random(40)),
        ]);
    }
}
