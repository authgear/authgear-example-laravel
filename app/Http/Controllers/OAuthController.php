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

        return redirect('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        return redirect('/');
    }
}
