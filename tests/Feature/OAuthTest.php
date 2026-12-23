<?php

namespace Tests\Feature;

use App\Http\Controllers\OAuthController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use Mockery;
use Tests\TestCase;

class OAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_redirects_to_authgear_and_stores_state(): void
    {
        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAuthorizationUrl')
            ->once()
            ->andReturn('https://example.authgear.cloud/oauth2/authorize?state=abc123');
        $provider->shouldReceive('getState')->once()->andReturn('abc123');

        $this->app->instance(GenericProvider::class, $provider);

        $response = $this->get('/login');

        $response->assertRedirect('https://example.authgear.cloud/oauth2/authorize?state=abc123');
        $response->assertSessionHas('oauth2state', 'abc123');
    }

    public function test_callback_rejects_mismatched_state(): void
    {
        $response = $this->withSession(['oauth2state' => 'expected-state'])
            ->get('/oauth/callback?code=test-code&state=wrong-state');

        $response->assertRedirect('/');
        $response->assertSessionHasErrors('oauth');
        $this->assertGuest();
    }

    public function test_callback_rejects_missing_state(): void
    {
        $response = $this->withSession(['oauth2state' => 'expected-state'])
            ->get('/oauth/callback?code=test-code');

        $response->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_callback_creates_user_and_logs_in(): void
    {
        $resourceOwner = Mockery::mock(ResourceOwnerInterface::class);
        $resourceOwner->shouldReceive('toArray')->andReturn([
            'sub' => 'authgear-uid-123',
            'email' => 'new@example.com',
            'email_verified' => true,
        ]);

        $token = $this->token();

        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAccessToken')
            ->once()
            ->with('authorization_code', ['code' => 'test-code'])
            ->andReturn($token);
        $provider->shouldReceive('getResourceOwner')
            ->once()
            ->with($token)
            ->andReturn($resourceOwner);

        $this->app->instance(GenericProvider::class, $provider);

        $response = $this->withSession(['oauth2state' => 'expected-state'])
            ->get('/oauth/callback?code=test-code&state=expected-state');

        $response->assertRedirect('/dashboard');
        $response->assertSessionHas('authgear.id_token', 'test-id-token');
        $response->assertSessionHas('authgear.token.refresh_token', 'test-refresh-token');
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'new@example.com',
            'oauth_uid' => 'authgear-uid-123',
        ]);
    }

    public function test_callback_creates_user_without_email(): void
    {
        $resourceOwner = Mockery::mock(ResourceOwnerInterface::class);
        $resourceOwner->shouldReceive('toArray')->andReturn([
            'sub' => 'authgear-uid-phone',
            'phone_number' => '+15555550100',
        ]);
        $token = $this->token();
        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAccessToken')->andReturn($token);
        $provider->shouldReceive('getResourceOwner')->andReturn($resourceOwner);
        $this->app->instance(GenericProvider::class, $provider);

        $response = $this->withSession(['oauth2state' => 's'])
            ->get('/oauth/callback?code=c&state=s');

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => null,
            'oauth_uid' => 'authgear-uid-phone',
        ]);
    }

    public function test_callback_links_verified_email_to_existing_user(): void
    {
        $existing = User::create([
            'name' => 'Existing User',
            'email' => 'existing@example.com',
            'password' => bcrypt('secret'),
        ]);

        $resourceOwner = Mockery::mock(ResourceOwnerInterface::class);
        $resourceOwner->shouldReceive('toArray')->andReturn([
            'sub' => 'authgear-uid-456',
            'email' => 'existing@example.com',
            'email_verified' => true,
        ]);
        $token = $this->token();
        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAccessToken')->andReturn($token);
        $provider->shouldReceive('getResourceOwner')->andReturn($resourceOwner);
        $this->app->instance(GenericProvider::class, $provider);

        $response = $this->withSession(['oauth2state' => 's'])
            ->get('/oauth/callback?code=c&state=s');

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($existing->fresh());
        $this->assertSame('authgear-uid-456', $existing->fresh()->oauth_uid);
        $this->assertSame(1, User::where('email', 'existing@example.com')->count());
    }

    public function test_callback_does_not_link_unverified_email(): void
    {
        User::create([
            'name' => 'Existing User',
            'email' => 'existing@example.com',
            'password' => bcrypt('secret'),
        ]);

        $resourceOwner = Mockery::mock(ResourceOwnerInterface::class);
        $resourceOwner->shouldReceive('toArray')->andReturn([
            'sub' => 'authgear-uid-789',
            'email' => 'existing@example.com',
            'email_verified' => false,
        ]);
        $token = $this->token();
        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAccessToken')->andReturn($token);
        $provider->shouldReceive('getResourceOwner')->andReturn($resourceOwner);
        $this->app->instance(GenericProvider::class, $provider);

        // The unverified email collides with the existing unique email, so creation
        // must fail loudly rather than silently take over the existing account.
        // Disable the framework exception handler so the QueryException thrown in
        // the controller propagates to expectException instead of rendering a 500.
        $this->withoutExceptionHandling();
        $this->expectException(\Illuminate\Database\QueryException::class);

        $this->withSession(['oauth2state' => 's'])
            ->get('/oauth/callback?code=c&state=s');
    }

    public function test_callback_handles_identity_provider_exception(): void
    {
        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAccessToken')
            ->andThrow(new IdentityProviderException('token error', 0, []));
        $this->app->instance(GenericProvider::class, $provider);

        $response = $this->withSession(['oauth2state' => 's'])
            ->get('/oauth/callback?code=c&state=s');

        $response->assertRedirect('/');
        $response->assertSessionHasErrors('oauth');
        $this->assertGuest();
    }

    public function test_callback_rejects_userinfo_without_sub(): void
    {
        $resourceOwner = Mockery::mock(\League\OAuth2\Client\Provider\ResourceOwnerInterface::class);
        $resourceOwner->shouldReceive('toArray')->andReturn([
            'email' => 'no-sub@example.com',
            'email_verified' => true,
        ]);
        $token = $this->token();
        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAccessToken')->andReturn($token);
        $provider->shouldReceive('getResourceOwner')->andReturn($resourceOwner);
        $this->app->instance(GenericProvider::class, $provider);

        $response = $this->withSession(['oauth2state' => 's'])
            ->get('/oauth/callback?code=c&state=s');

        $response->assertRedirect('/');
        $response->assertSessionHasErrors('oauth');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_logout_clears_session_and_redirects_to_authgear_end_session(): void
    {
        config([
            'authgear.end_session_endpoint' => 'https://example.authgear.cloud/oauth2/end_session',
            'authgear.post_logout_redirect_uri' => 'http://localhost:8000/',
        ]);

        $user = User::create([
            'name' => 'User',
            'email' => 'user@example.com',
            'oauth_uid' => 'uid-1',
            'password' => bcrypt('x'),
        ]);

        $response = $this->actingAs($user)
            ->withSession(['authgear.id_token' => 'test-id-token'])
            ->post('/logout');

        $response->assertRedirect('https://example.authgear.cloud/oauth2/end_session?'.http_build_query([
            'post_logout_redirect_uri' => 'http://localhost:8000/',
            'id_token_hint' => 'test-id-token',
        ]));
        $this->assertGuest();
    }

    public function test_access_token_refreshes_an_expired_token(): void
    {
        $session = $this->app['session.store'];
        $session->put('authgear.token', [
            'access_token' => 'old-access-token',
            'refresh_token' => 'old-refresh-token',
            'expires' => time() - 60,
        ]);
        $request = Request::create('/');
        $request->setLaravelSession($session);

        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAccessToken')
            ->once()
            ->with('refresh_token', ['refresh_token' => 'old-refresh-token'])
            ->andReturn(new AccessToken(['access_token' => 'new-access-token', 'expires_in' => 3600]));

        $this->assertSame('new-access-token', OAuthController::accessToken($request, $provider));
        $this->assertSame('old-refresh-token', $session->get('authgear.token.refresh_token'));
    }

    private function token(): AccessToken
    {
        return new AccessToken([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'id_token' => 'test-id-token',
            'expires_in' => 3600,
        ]);
    }
}
