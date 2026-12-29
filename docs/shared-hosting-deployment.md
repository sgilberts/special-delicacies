# Shared hosting deployment settings

The production frontend and API are separate origins:

- Frontend: `https://sd.ihosteller.com`
- Backend: `https://sd-api.ihosteller.com`

## Backend `.env`

Set these values in the backend's real `.env` file in the hosting control panel. Do not publish the `.env` file or put database credentials and `APP_KEY` in the frontend.

```dotenv
APP_URL=https://sd-api.ihosteller.com
CORS_ALLOWED_ORIGINS=https://sd.ihosteller.com
SANCTUM_STATEFUL_DOMAINS=sd.ihosteller.com,sd-api.ihosteller.com
```

Keep `SESSION_SECURE_COOKIE=true` for HTTPS. The API uses bearer tokens for sign-in; the CORS origin must match the frontend origin exactly. After changing environment values, clear Laravel's cached configuration (for example, `php artisan config:clear`; then run `php artisan config:cache` if the hosting setup uses cached config).

Check the API CORS response from a terminal:

```sh
curl -i -X OPTIONS https://sd-api.ihosteller.com/api/v1/auth/login \
  -H 'Origin: https://sd.ihosteller.com' \
  -H 'Access-Control-Request-Method: POST' \
  -H 'Access-Control-Request-Headers: authorization,content-type'
```

The response should include `Access-Control-Allow-Origin: https://sd.ihosteller.com` and `Access-Control-Allow-Credentials: true`.

## Frontend build

Set `frontend/.env` before building, or rely on the production host fallback in the app:

```dotenv
VITE_API_BASE_URL=https://sd-api.ihosteller.com/api/v1
```

Build with `cd frontend` and `npm run build`, then upload the contents of `frontend/dist` to the frontend document root. Use the server `.env` for persistent CORS and Laravel settings; the browser no longer offers a public deployment/API-URL override page.

## Backend installation and deployment management

Initialise the database from the hosting shell with `php artisan deploy:install`
(`--status` first to see what is missing), then enable **Deployment Management** in the
administrator Settings page when the Super Administrator needs the deployment panel.
Both paths run only `migrate` and the approved seeders, never a reset or wipe. Full
details, including how the feature switch answers 404 while it is off, are in
[DEPLOYMENT-INSTALLATION-AND-MANAGEMENT.md](DEPLOYMENT-INSTALLATION-AND-MANAGEMENT.md).
