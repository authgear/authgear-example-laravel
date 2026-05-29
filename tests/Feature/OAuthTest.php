<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        // NOTE: GenericProvider::getResourceOwner(AccessToken $token) type-hints the
        // CONCRETE AccessToken, so the token mock must be of AccessToken, not the
        // AccessTokenInterface the plan listed (mocking the interface throws a TypeError).
        $token = Mockery::mock(AccessToken::class);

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
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'new@example.com',
            'oauth_uid' => 'authgear-uid-123',
        ]);
    }
}
