# Add User Authentication to a Laravel App with Authgear and OAuth 2.0

This is an example Laravel application showing how to add user authentication
using [Authgear](https://www.authgear.com) via OpenID Connect (OIDC) and OAuth 2.0.

It targets **Laravel 13** and **PHP 8.3+**.

## What it demonstrates

- Redirecting users to Authgear to sign in (`/login`).
- Handling the OAuth 2.0 authorization-code callback with **state (CSRF) validation**.
- Exchanging the code for tokens and reading the user's profile from the OIDC
  UserInfo endpoint.
- Creating a local `User` keyed by the stable Authgear subject (`sub`) and
  safely linking to an existing account only when the email is **verified**.
- Keeping the Authgear tokens in the server-side session and refreshing an
  expired access token (`OAuthController::accessToken()`) for calling your API.
- Signing the user out of both the app and Authgear (`/logout`).

The Authgear integration lives in:

- `config/authgear.php` — configuration (reads `AUTHGEAR_*` env vars).
- `app/Providers/AppServiceProvider.php` — binds the OAuth provider.
- `app/Http/Controllers/OAuthController.php` — the OAuth flow.

## Prerequisites

- PHP 8.3+
- Composer 2
- Node.js 20.19+ or 22.12+ and npm

## Setup

1. Sign up for a free Authgear account and create an application of type
   **OIDC Client Application (Regular Web App)**.

2. In the Authgear portal, add this URI to your application's
   **Authorized Redirect URIs**:

   ```
   http://localhost:8000/oauth/callback
   ```

   and this one to its **Post Logout Redirect URIs**:

   ```
   http://localhost:8000/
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
   AUTHGEAR_POST_LOGOUT_REDIRECT_URI=http://localhost:8000/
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
<https://docs.authgear.com/get-started/regular-web-app/laravel>
