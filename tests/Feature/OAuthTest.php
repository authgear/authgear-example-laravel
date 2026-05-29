<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use League\OAuth2\Client\Provider\GenericProvider;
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
}
