<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_redirects_to_authgear(): void
    {
        $provider = \Mockery::mock(\League\OAuth2\Client\Provider\GenericProvider::class);
        $provider->shouldReceive('getAuthorizationUrl')->andReturn('https://example.authgear.cloud/oauth2/authorize');
        $provider->shouldReceive('getState')->andReturn('state');
        $this->app->instance(\League\OAuth2\Client\Provider\GenericProvider::class, $provider);

        $response = $this->get('/login');

        $response->assertRedirect('https://example.authgear.cloud/oauth2/authorize');
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}
