# Laravel 12 Upgrade + Authgear OAuth Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Bring this Authgear + Laravel reference app onto Laravel 12 (PHP 8.2+) and fix the OAuth/OIDC integration so other developers can safely copy it.

**Architecture:** Laravel 9 → 12 is a re-scaffold, not an incremental bump — the L11/12 skeleton removed `app/Http/Kernel.php`, `app/Console/Kernel.php`, the default middleware classes, and most config files (config now lives in `bootstrap/app.php`). We generate a fresh Laravel 12 + Breeze (Blade) skeleton in a temp directory, copy it over the repo (preserving `.git`, custom code, and docs), then re-apply the Authgear integration as a small set of focused files. The OAuth provider becomes a container-bound, injectable `GenericProvider` so the controller is unit-testable and reads from `config()` (not `env()`), with OAuth `state` (CSRF) validation, graceful error handling, secure account-linking, and Authgear logout.

**Tech Stack:** PHP 8.2+, Laravel 12, Laravel Breeze 2.x (Blade + Alpine + Tailwind via Vite), `league/oauth2-client` ^2.7, PHPUnit (Laravel default), Mockery.

---

## File Structure

After this plan the Authgear-specific surface area is these files (everything else is stock Laravel 12 + Breeze):

- `config/authgear.php` — **Create.** Single source of truth for Authgear settings; reads `env()` so `php artisan config:cache` works.
- `app/Providers/AppServiceProvider.php` — **Modify.** Binds `League\OAuth2\Client\Provider\GenericProvider` from `config('authgear.*')` so it is injectable and mockable.
- `app/Http/Controllers/OAuthController.php` — **Create (port + fix).** Injects the provider; `startAuthorization()` stores `state`; `handleRedirect()` validates `state`, handles errors, finds-or-creates the user; `logout()` ends the Authgear session.
- `app/Models/User.php` — **Modify.** Add `oauth_uid` to `$fillable` and `password`/`remember_token` to `$hidden` (stock), keep `casts()`.
- `database/migrations/0001_01_01_000000_create_users_table.php` — **Modify.** Add nullable `oauth_uid` column.
- `routes/web.php` — **Modify.** Wire `/login`, `/oauth/callback`, `/logout` to `OAuthController`; name the login route `login`.
- `routes/auth.php` — **Modify.** Remove Breeze's duplicate `GET login` route so it does not collide with the Authgear login route name.
- `tests/Feature/OAuthTest.php` — **Create.** Feature tests for the full OAuth flow using a mocked provider.
- `tests/Feature/Auth/AuthenticationTest.php` — **Modify.** Fix the Breeze test that assumes `GET /login` renders a view (it now redirects to Authgear).
- `.env.example` — **Modify.** Keep the four `AUTHGEAR_*` keys; default `DB_CONNECTION=sqlite` so the app runs with zero DB setup.
- `README.md` — **Rewrite.** Accurate, complete setup steps.

---

## Phase 1 — Re-scaffold onto Laravel 12 + Breeze

### Task 1: Generate the Laravel 12 + Breeze skeleton and copy it over the repo

**Files:**
- Modify: the entire repo skeleton (framework files), preserving `.git/`, `README.md`, `docs/`, and the custom files listed below.

- [ ] **Step 1: Confirm starting point is clean**

Run: `git status --porcelain`
Expected: empty output (clean tree). If not, stop and commit/stash first.

- [ ] **Step 2: Create a branch for the upgrade**

```bash
git checkout -b upgrade/laravel-12
```

- [ ] **Step 3: Back up the custom files we will re-apply later**

These are the only files carrying Authgear logic today. Copy them aside so we can diff against them while re-applying in Phase 2–4.

```bash
mkdir -p /tmp/authgear-port
cp app/Http/Controllers/OAuthController.php /tmp/authgear-port/OAuthController.old.php
cp app/Models/User.php /tmp/authgear-port/User.old.php
cp routes/web.php /tmp/authgear-port/web.old.php
cp .env.example /tmp/authgear-port/env.old.example
```

- [ ] **Step 4: Generate a fresh Laravel 12 app in a temp directory**

```bash
cd /tmp
rm -rf authgear-l12
composer create-project laravel/laravel authgear-l12 "^12.0" --no-interaction
```

Expected: completes with "Application key set successfully." and a `/tmp/authgear-l12` directory containing a Laravel 12 skeleton (verify: `grep '"laravel/framework"' /tmp/authgear-l12/composer.json` shows `^12.0`).

- [ ] **Step 5: Install Breeze (Blade stack) into the temp app**

```bash
cd /tmp/authgear-l12
composer require laravel/breeze --dev --no-interaction
php artisan breeze:install blade --no-interaction
```

Expected: Breeze publishes auth controllers, `routes/auth.php`, Blade views, and updates `package.json`/`tailwind.config.js`/`vite.config.js`. Command ends with "Breeze scaffolding installed successfully."

- [ ] **Step 6: Add the OAuth client library to the temp app's composer.json**

```bash
cd /tmp/authgear-l12
composer require league/oauth2-client "^2.7" --no-interaction
```

Expected: `league/oauth2-client` appears under `require` in `/tmp/authgear-l12/composer.json`.

- [ ] **Step 7: Copy the fresh skeleton over the repo, preserving git/docs/README and our DB**

Run from the repo root (`/Users/fung/dev/authgear-example-laravel`):

```bash
cd /Users/fung/dev/authgear-example-laravel
rsync -a --delete \
  --exclude '.git/' \
  --exclude 'docs/' \
  --exclude 'README.md' \
  --exclude '.env' \
  --exclude 'node_modules/' \
  --exclude 'vendor/' \
  /tmp/authgear-l12/ ./
```

Expected: repo now contains the Laravel 12 skeleton. Verify the old skeleton is gone and the new layout exists:

```bash
test ! -f app/Http/Kernel.php && test -f bootstrap/app.php && echo "OK: L12 layout"
```
Expected: `OK: L12 layout`

- [ ] **Step 8: Install PHP and JS dependencies in the repo**

```bash
cd /Users/fung/dev/authgear-example-laravel
composer install
npm install
```

Expected: both complete without errors; `vendor/` and `node_modules/` exist.

- [ ] **Step 9: Prepare the local environment (SQLite so it runs with no DB server)**

```bash
cp .env.example .env || true
php artisan key:generate
sed -i '' 's/^DB_CONNECTION=.*/DB_CONNECTION=sqlite/' .env
sed -i '' '/^DB_HOST=/d; /^DB_PORT=/d; /^DB_DATABASE=/d; /^DB_USERNAME=/d; /^DB_PASSWORD=/d' .env
touch database/database.sqlite
```

Expected: `.env` has `DB_CONNECTION=sqlite` and the MySQL-specific keys removed; `database/database.sqlite` exists.

- [ ] **Step 10: Commit the raw upgrade (before re-applying Authgear code)**

```bash
git add -A
git commit -m "chore: re-scaffold onto Laravel 12 + Breeze (Blade)

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 2: Verify the stock app boots and the default test suite passes

**Files:**
- Test: `tests/` (the Breeze-generated suite)

- [ ] **Step 1: Run migrations against SQLite**

Run: `php artisan migrate --force`
Expected: `create_users_table`, `create_cache_table`, `create_jobs_table` run successfully (Laravel 12 ships these three migration files).

- [ ] **Step 2: Confirm the framework version**

Run: `php artisan --version`
Expected: `Laravel Framework 12.x.x`

- [ ] **Step 3: Run the full default test suite**

Run: `php artisan test`
Expected: all Breeze + example tests PASS. (We have not yet broken anything — the `/login` collision is introduced in Phase 4, where we also fix the affected test.)

- [ ] **Step 4: Build front-end assets to confirm Vite config is valid**

Run: `npm run build`
Expected: Vite build completes, writing to `public/build/`.

- [ ] **Step 5: Commit (lockfiles only, if changed)**

```bash
git add -A
git commit -m "chore: run migrations and verify default suite on Laravel 12

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>" || echo "nothing to commit"
```

---

## Phase 2 — Authgear configuration, provider binding, and user schema

### Task 3: Create the Authgear config file and update `.env.example`

**Files:**
- Create: `config/authgear.php`
- Modify: `.env.example`

- [ ] **Step 1: Create `config/authgear.php`**

```php
<?php

return [
    // Your Authgear project endpoint, e.g. https://my-project.authgear.cloud
    'project_url' => env('AUTHGEAR_PROJECT_URL', ''),

    'client_id' => env('AUTHGEAR_APP_CLIENT_ID', ''),
    'client_secret' => env('AUTHGEAR_APP_CLIENT_SECRET', ''),
    'redirect_uri' => env('AUTHGEAR_APP_REDIRECT_URI', ''),

    // OAuth 2.0 / OIDC scopes requested during authorization.
    'scopes' => env('AUTHGEAR_SCOPES', 'openid email profile'),

    // OIDC endpoints derived from the project URL.
    'authorize_endpoint' => env('AUTHGEAR_PROJECT_URL', '').'/oauth2/authorize',
    'token_endpoint' => env('AUTHGEAR_PROJECT_URL', '').'/oauth2/token',
    'userinfo_endpoint' => env('AUTHGEAR_PROJECT_URL', '').'/oauth2/userInfo',
    'end_session_endpoint' => env('AUTHGEAR_PROJECT_URL', '').'/oauth2/end_session',
];
```

- [ ] **Step 2: Add the Authgear keys to `.env.example`**

Append these lines to `.env.example` (the file was regenerated by the scaffold and no longer has them):

```
# Authgear OAuth 2.0 / OIDC configuration
AUTHGEAR_PROJECT_URL=
AUTHGEAR_APP_CLIENT_ID=
AUTHGEAR_APP_CLIENT_SECRET=
AUTHGEAR_APP_REDIRECT_URI=http://localhost:8000/oauth/callback
```

- [ ] **Step 3: Default `.env.example` to SQLite**

In `.env.example`, change the database block so the app runs with no external DB. Replace:

```
DB_CONNECTION=mysql
# DB_HOST=127.0.0.1
# DB_PORT=3306
# DB_DATABASE=laravel
# DB_USERNAME=root
# DB_PASSWORD=
```
with:
```
DB_CONNECTION=sqlite
# DB_HOST=127.0.0.1
# DB_PORT=3306
# DB_DATABASE=laravel
# DB_USERNAME=root
# DB_PASSWORD=
```
(Laravel 12's `.env.example` ships the host/port/etc. already commented; only the `DB_CONNECTION` line needs changing. If your generated file lists them uncommented, comment them out to match.)

- [ ] **Step 4: Verify config loads**

Run: `php artisan config:clear && php artisan tinker --execute="echo config('authgear.token_endpoint');"`
Expected: prints `/oauth2/token` (empty project URL + suffix), with no error — proves the file is valid PHP and registered.

- [ ] **Step 5: Commit**

```bash
git add config/authgear.php .env.example
git commit -m "feat: add config/authgear.php and Authgear env keys

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 4: Bind the OAuth `GenericProvider` in the container

**Files:**
- Modify: `app/Providers/AppServiceProvider.php`

- [ ] **Step 1: Add the binding in `register()`**

Replace the body of `app/Providers/AppServiceProvider.php` with:

```php
<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use League\OAuth2\Client\Provider\GenericProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(GenericProvider::class, function () {
            return new GenericProvider([
                'clientId' => config('authgear.client_id'),
                'clientSecret' => config('authgear.client_secret'),
                'redirectUri' => config('authgear.redirect_uri'),
                'urlAuthorize' => config('authgear.authorize_endpoint'),
                'urlAccessToken' => config('authgear.token_endpoint'),
                'urlResourceOwnerDetails' => config('authgear.userinfo_endpoint'),
            ]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
```

- [ ] **Step 2: Verify the binding resolves**

Run: `php artisan tinker --execute="echo get_class(app(League\OAuth2\Client\Provider\GenericProvider::class));"`
Expected: prints `League\OAuth2\Client\Provider\GenericProvider`

- [ ] **Step 3: Commit**

```bash
git add app/Providers/AppServiceProvider.php
git commit -m "feat: bind Authgear OAuth provider in the container

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 5: Add `oauth_uid` to the users table and model

**Files:**
- Modify: `database/migrations/0001_01_01_000000_create_users_table.php`
- Modify: `app/Models/User.php`

- [ ] **Step 1: Add the `oauth_uid` column to the users migration**

In `database/migrations/0001_01_01_000000_create_users_table.php`, inside the `Schema::create('users', ...)` closure, add the `oauth_uid` line after the `email` column. The block becomes:

```php
Schema::create('users', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->string('email')->unique();
    $table->string('oauth_uid')->nullable()->index();
    $table->timestamp('email_verified_at')->nullable();
    $table->string('password');
    $table->rememberToken();
    $table->timestamps();
});
```

- [ ] **Step 2: Add `oauth_uid` to the User model's `$fillable`**

In `app/Models/User.php`, update the `$fillable` array:

```php
protected $fillable = [
    'name',
    'email',
    'oauth_uid',
    'password',
];
```

Leave `$hidden` and the `casts()` method exactly as the Laravel 12 scaffold generated them (do not re-add a `$casts` property — Laravel 12 uses a `casts()` method).

- [ ] **Step 3: Re-run migrations fresh**

Run: `php artisan migrate:fresh --force`
Expected: tables recreated; no errors.

- [ ] **Step 4: Verify the column exists**

Run: `php artisan tinker --execute="echo \Illuminate\Support\Facades\Schema::hasColumn('users','oauth_uid') ? 'yes' : 'no';"`
Expected: `yes`

- [ ] **Step 5: Commit**

```bash
git add database/migrations/0001_01_01_000000_create_users_table.php app/Models/User.php
git commit -m "feat: add oauth_uid to users table and model

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

---

## Phase 3 — OAuth controller (TDD)

> The controller is built test-first. Routes are wired in Task 6 so the feature tests have endpoints to hit; the controller methods start as stubs and each is implemented to make its test pass.

### Task 6: Wire routes and create the controller skeleton

**Files:**
- Create: `app/Http/Controllers/OAuthController.php`
- Modify: `routes/web.php`
- Modify: `routes/auth.php`

- [ ] **Step 1: Create the controller with injected provider and stub methods**

Create `app/Http/Controllers/OAuthController.php`:

```php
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
        return redirect('/');
    }

    public function handleRedirect(Request $request): RedirectResponse
    {
        return redirect('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        return redirect('/');
    }
}
```

- [ ] **Step 2: Wire the routes in `routes/web.php`**

Replace the contents of `routes/web.php` with:

```php
<?php

use App\Http\Controllers\OAuthController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('index');
});

// Authgear OAuth 2.0 / OIDC flow.
Route::get('/login', [OAuthController::class, 'startAuthorization'])->name('login');
Route::get('/oauth/callback', [OAuthController::class, 'handleRedirect']);
Route::post('/logout', [OAuthController::class, 'logout'])->name('logout');

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
```

Note: the `verified` middleware was removed from `/dashboard` because Authgear users are not created via Laravel's email-verification flow.

- [ ] **Step 3: Remove Breeze's duplicate login + logout routes from `routes/auth.php`**

Breeze's generated `routes/auth.php` defines `GET login`, `POST login`, and `POST logout`, which now collide with the Authgear routes above. In `routes/auth.php`:

1. Delete the two lines inside the `guest` middleware group:
```php
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('login', [AuthenticatedSessionController::class, 'store']);
```
2. Delete this block at the end of the `auth` middleware group:
```php
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');
```

Leave the registration, password-reset, password-confirmation, and email-verification routes intact (scope B keeps Breeze's other flows).

- [ ] **Step 4: Verify routes are registered without collisions**

Run: `php artisan route:list --columns=method,uri,name`
Expected: a single `GET|HEAD  login ... login` row and a single `POST  logout ... logout` row (no "Multiple routes with the same name" warning), plus `GET  oauth/callback`.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/OAuthController.php routes/web.php routes/auth.php
git commit -m "feat: wire Authgear OAuth routes and controller skeleton

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 7: `startAuthorization` redirects to Authgear and stores the CSRF state

**Files:**
- Create: `tests/Feature/OAuthTest.php`
- Modify: `app/Http/Controllers/OAuthController.php`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/OAuthTest.php`:

```php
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
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=test_login_redirects_to_authgear_and_stores_state`
Expected: FAIL — the stub redirects to `/`, not the authorize URL.

- [ ] **Step 3: Implement `startAuthorization`**

In `app/Http/Controllers/OAuthController.php`, replace the `startAuthorization` method body:

```php
    public function startAuthorization(Request $request): RedirectResponse
    {
        $authorizationUrl = $this->provider->getAuthorizationUrl([
            'scope' => config('authgear.scopes'),
        ]);

        // Persist the state value to validate it on the callback (CSRF protection).
        $request->session()->put('oauth2state', $this->provider->getState());

        return redirect()->away($authorizationUrl);
    }
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=test_login_redirects_to_authgear_and_stores_state`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/OAuthTest.php app/Http/Controllers/OAuthController.php
git commit -m "feat: redirect to Authgear and store OAuth state on login

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 8: `handleRedirect` rejects an invalid/missing state

**Files:**
- Modify: `tests/Feature/OAuthTest.php`
- Modify: `app/Http/Controllers/OAuthController.php`

- [ ] **Step 1: Write the failing tests**

Add these methods to `tests/Feature/OAuthTest.php`:

```php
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
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php artisan test --filter=OAuthTest`
Expected: the two new tests FAIL (stub returns redirect to `/` but sets no errors and the assertions on `assertSessionHasErrors` fail; `assertGuest` may pass coincidentally — both new tests must be red on the errors assertion).

- [ ] **Step 3: Implement the state check in `handleRedirect`**

In `app/Http/Controllers/OAuthController.php`, replace the `handleRedirect` method body:

```php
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
```

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php artisan test --filter=OAuthTest`
Expected: all three OAuth tests so far PASS.

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/OAuthTest.php app/Http/Controllers/OAuthController.php
git commit -m "feat: validate OAuth state on callback to prevent CSRF

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 9: `handleRedirect` creates a user and logs them in (happy path)

**Files:**
- Modify: `tests/Feature/OAuthTest.php`
- Modify: `app/Http/Controllers/OAuthController.php`

- [ ] **Step 1: Write the failing test**

Add to `tests/Feature/OAuthTest.php` (also add the imports `use League\OAuth2\Client\Provider\ResourceOwnerInterface;` and `use League\OAuth2\Client\Token\AccessTokenInterface;` at the top of the file):

```php
    public function test_callback_creates_user_and_logs_in(): void
    {
        $resourceOwner = Mockery::mock(ResourceOwnerInterface::class);
        $resourceOwner->shouldReceive('toArray')->andReturn([
            'sub' => 'authgear-uid-123',
            'email' => 'new@example.com',
            'email_verified' => true,
        ]);

        $token = Mockery::mock(AccessTokenInterface::class);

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
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=test_callback_creates_user_and_logs_in`
Expected: FAIL — the controller still returns `redirect('/')` after the state check and never exchanges the code or creates a user.

- [ ] **Step 3: Implement token exchange, user creation, and login**

In `app/Http/Controllers/OAuthController.php`, replace the `return redirect('/');` at the end of `handleRedirect` with:

```php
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
```

Then add this private method to the controller (below `logout`):

```php
    private function findOrCreateUser(array $userInfo): User
    {
        // Match on the stable Authgear subject identifier, never on email alone.
        $user = User::query()->where('oauth_uid', $userInfo['sub'])->first();

        if ($user) {
            return $user;
        }

        return User::create([
            'name' => $userInfo['email'] ?? $userInfo['sub'],
            'email' => $userInfo['email'] ?? null,
            'oauth_uid' => $userInfo['sub'],
            // OAuth users never sign in with a local password; store a random one.
            'password' => Hash::make(Str::random(40)),
        ]);
    }
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=test_callback_creates_user_and_logs_in`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/OAuthTest.php app/Http/Controllers/OAuthController.php
git commit -m "feat: create user and establish session on OAuth callback

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 10: `handleRedirect` links a verified email to an existing account (and never an unverified one)

**Files:**
- Modify: `tests/Feature/OAuthTest.php`
- Modify: `app/Http/Controllers/OAuthController.php`

- [ ] **Step 1: Write the failing tests**

Add to `tests/Feature/OAuthTest.php` (add `use App\Models\User;` to the imports):

```php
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
        $token = Mockery::mock(AccessTokenInterface::class);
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
        $token = Mockery::mock(AccessTokenInterface::class);
        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('getAccessToken')->andReturn($token);
        $provider->shouldReceive('getResourceOwner')->andReturn($resourceOwner);
        $this->app->instance(GenericProvider::class, $provider);

        // The unverified email collides with the existing unique email, so creation
        // must fail loudly rather than silently take over the existing account.
        $this->expectException(\Illuminate\Database\QueryException::class);

        $this->withSession(['oauth2state' => 's'])
            ->get('/oauth/callback?code=c&state=s');
    }
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php artisan test --filter=test_callback_links_verified_email_to_existing_user`
Expected: FAIL — current `findOrCreateUser` does not link by email, so it tries to create a second row with a duplicate email and throws (the link test fails because no link happens / a DB error occurs).

- [ ] **Step 3: Implement secure email linking**

In `app/Http/Controllers/OAuthController.php`, replace the `findOrCreateUser` method with:

```php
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
```

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php artisan test --filter=OAuthTest`
Expected: all OAuth tests PASS.

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/OAuthTest.php app/Http/Controllers/OAuthController.php
git commit -m "feat: securely link verified Authgear email to existing account

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 11: `logout` ends the local and Authgear sessions

**Files:**
- Modify: `tests/Feature/OAuthTest.php`
- Modify: `app/Http/Controllers/OAuthController.php`

- [ ] **Step 1: Write the failing test**

Add to `tests/Feature/OAuthTest.php`:

```php
    public function test_logout_clears_session_and_redirects_to_authgear_end_session(): void
    {
        config(['authgear.end_session_endpoint' => 'https://example.authgear.cloud/oauth2/end_session']);

        $user = User::create([
            'name' => 'User',
            'email' => 'user@example.com',
            'oauth_uid' => 'uid-1',
            'password' => bcrypt('x'),
        ]);

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect('https://example.authgear.cloud/oauth2/end_session');
        $this->assertGuest();
    }
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=test_logout_clears_session_and_redirects_to_authgear_end_session`
Expected: FAIL — the stub `logout` redirects to `/` and does not log the user out.

- [ ] **Step 3: Implement `logout`**

In `app/Http/Controllers/OAuthController.php`, replace the `logout` method body:

```php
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
```

(The `!== '/oauth2/end_session'` guard skips the redirect when `AUTHGEAR_PROJECT_URL` is unset, e.g. in a partial local setup.)

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=test_logout_clears_session_and_redirects_to_authgear_end_session`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/OAuthTest.php app/Http/Controllers/OAuthController.php
git commit -m "feat: end Authgear session on logout

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

---

## Phase 4 — Fix the Breeze test broken by the login change, then verify everything

### Task 12: Update the Breeze authentication test for OAuth-based login

**Files:**
- Modify: `tests/Feature/Auth/AuthenticationTest.php`

- [ ] **Step 1: Run the suite to see what the login change broke**

Run: `php artisan test --filter=AuthenticationTest`
Expected: `test_login_screen_can_be_rendered` FAILS — it asserts `GET /login` returns 200 with the login view, but `/login` now redirects (302) to Authgear.

- [ ] **Step 2: Replace the render assertion with a redirect assertion**

In `tests/Feature/Auth/AuthenticationTest.php`, replace the `test_login_screen_can_be_rendered` method:

```php
    public function test_login_redirects_to_authgear(): void
    {
        $provider = \Mockery::mock(\League\OAuth2\Client\Provider\GenericProvider::class);
        $provider->shouldReceive('getAuthorizationUrl')->andReturn('https://example.authgear.cloud/oauth2/authorize');
        $provider->shouldReceive('getState')->andReturn('state');
        $this->app->instance(\League\OAuth2\Client\Provider\GenericProvider::class, $provider);

        $response = $this->get('/login');

        $response->assertRedirect('https://example.authgear.cloud/oauth2/authorize');
    }
```

- [ ] **Step 3: Remove or adapt the password-login tests that POST to `/login`**

`AuthenticationTest` also contains `test_users_can_authenticate_using_the_login_screen` and `test_users_can_not_authenticate_with_invalid_password`, which `POST /login`. That route no longer exists (removed in Task 6). Delete both methods — Authgear, not Breeze's password form, owns interactive login now. Keep `test_users_can_logout` only if it still passes against the new `POST /logout`; if it asserts the post-logout redirect target is `/`, update its `assertRedirect('/')` to allow either `/` or the configured end-session URL (in the test env `AUTHGEAR_PROJECT_URL` is empty, so it redirects to `/` — the existing assertion should pass). Run it to confirm.

- [ ] **Step 4: Run the test file to verify it passes**

Run: `php artisan test --filter=AuthenticationTest`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Auth/AuthenticationTest.php
git commit -m "test: update Breeze auth test for Authgear-based login

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

### Task 13: Full verification and dependency audit

**Files:**
- None (verification only)

- [ ] **Step 1: Run the entire test suite**

Run: `php artisan test`
Expected: ALL tests PASS (Breeze suite + new `OAuthTest`).

- [ ] **Step 2: Confirm config caching works (the original env() bug)**

```bash
php artisan config:cache
php artisan route:list --columns=uri,name >/dev/null && echo "OK: boots with cached config"
php artisan config:clear
```
Expected: `OK: boots with cached config` (proves the controller no longer reads `env()` at request time).

- [ ] **Step 3: Audit dependencies for known advisories**

```bash
composer audit
npm audit --omit=dev || true
```
Expected: `composer audit` reports no known vulnerabilities. Note any `npm audit` findings in the PR description rather than force-fixing.

- [ ] **Step 4: Confirm assets build**

Run: `npm run build`
Expected: Vite build succeeds.

- [ ] **Step 5: Commit any lockfile changes**

```bash
git add -A
git commit -m "chore: verify suite, config cache, and dependency audit on Laravel 12

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>" || echo "nothing to commit"
```

### Task 14: Rewrite the README for the upgraded reference app

**Files:**
- Modify: `README.md`

- [ ] **Step 1: Replace `README.md` with accurate, complete instructions**

```markdown
# Add User Authentication to a Laravel App with Authgear and OAuth 2.0

This is an example Laravel application showing how to add user authentication
using [Authgear](https://www.authgear.com) via OpenID Connect (OIDC) and OAuth 2.0.

It targets **Laravel 12** and **PHP 8.2+**.

## What it demonstrates

- Redirecting users to Authgear to sign in (`/login`).
- Handling the OAuth 2.0 authorization-code callback with **state (CSRF) validation**.
- Exchanging the code for tokens and reading the user's profile from the OIDC
  UserInfo endpoint.
- Creating a local `User` keyed by the stable Authgear subject (`sub`) and
  safely linking to an existing account only when the email is **verified**.
- Signing the user out of both the app and Authgear (`/logout`).

The Authgear integration lives in:

- `config/authgear.php` — configuration (reads `AUTHGEAR_*` env vars).
- `app/Providers/AppServiceProvider.php` — binds the OAuth provider.
- `app/Http/Controllers/OAuthController.php` — the OAuth flow.

## Prerequisites

- PHP 8.2+
- Composer 2
- Node.js 18+ and npm

## Setup

1. Sign up for a free Authgear account and create an application of type
   **OIDC Client Application (Regular Web App)**.

2. In the Authgear portal, add this redirect URI to your application:

   ```
   http://localhost:8000/oauth/callback
   ```

3. Clone and install dependencies:

   ```bash
   composer install
   npm install
   ```

4. Create your environment file and generate an app key:

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

5. Fill in the Authgear values in `.env`:

   ```
   AUTHGEAR_PROJECT_URL=https://your-project.authgear.cloud
   AUTHGEAR_APP_CLIENT_ID=your-client-id
   AUTHGEAR_APP_CLIENT_SECRET=your-client-secret
   AUTHGEAR_APP_REDIRECT_URI=http://localhost:8000/oauth/callback
   ```

   The app uses SQLite by default, so no database server is required. Create the
   database file:

   ```bash
   touch database/database.sqlite
   ```

6. Run migrations and build front-end assets:

   ```bash
   php artisan migrate
   npm run build
   ```

7. Start the app:

   ```bash
   php artisan serve
   ```

   Open http://localhost:8000 and click **Login**.

## Running tests

```bash
php artisan test
```

## Learn more

For a step-by-step guide, see the Authgear docs:
<https://docs.authgear.com/get-started/regular-web-app>
```

- [ ] **Step 2: Verify the documented commands work from a clean state**

Run (in a scratch checkout or after `git stash`-ing local `.env`): follow steps 3–7 above and confirm `php artisan serve` boots and `/` renders the welcome page.
Expected: home page loads; clicking Login redirects to your Authgear domain.

- [ ] **Step 3: Commit**

```bash
git add README.md
git commit -m "docs: rewrite README for Laravel 12 + hardened Authgear flow

Co-Authored-By: Claude Opus 4.8 (1M context) <noreply@anthropic.com>"
```

---

## Self-Review Notes

- **Spec coverage (scope B = "full upgrade to Laravel 12 + the OAuth fixes"):**
  - Laravel 12 / PHP 8.2 upgrade → Tasks 1–2.
  - `env()` in controller → fixed via `config/authgear.php` + container binding (Tasks 3–4).
  - Missing `state` validation → Task 8.
  - `$_GET` usage → replaced with `$request->query()` (Tasks 8–9).
  - `exit()` on error → replaced with `report()` + redirect-with-errors (Task 9).
  - Account-linking by email takeover risk → verified-email-only linking (Task 10).
  - `openid`-only scope → `openid email profile` (Tasks 3, 7).
  - No Authgear logout → Task 11.
  - README inaccuracies → Task 14.
- **Not in scope B** (deferred, per the earlier assessment): removing Breeze's password/registration flows entirely (item 3 "mixed auth story"). This plan keeps Breeze's other routes and only resolves the `/login` + `/logout` route-name collision.
- **Type/name consistency:** the provider is `League\OAuth2\Client\Provider\GenericProvider` throughout; `findOrCreateUser(array $userInfo): User` is defined once (Task 9) and refined once (Task 10) with the same signature; the `oauth2state` session key is written in Task 7 and read in Task 8; the `oauth` error bag key is consistent across Tasks 8–9.
- **Verification before completion:** the final full suite + config-cache check is Task 13; do not claim done until `php artisan test` is green with config cached.
```