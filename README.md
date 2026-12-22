# Willhaben scraper dashboard

Symfony application that scrapes Austrian property listings (willhaben.at and ImmoScout24.at), stores them with Doctrine, and serves a dashboard for browsing and triggering scrapes.

## Development

The project is standard Symfony; Docker images are defined in `Dockerfile` and `docker-compose.yml`. Install PHP dependencies with Composer and run the test suite with PHPUnit:

```bash
composer install
vendor/bin/phpunit
```

## HTTP endpoints

- `GET /houses`, `GET /land` — dashboards and search form.
- `GET /listings/{id}`, `GET /starred` — listing details and starred listings.
- `POST /dispatch` — dispatches `FetchAllListingsMessage` for both sources. This endpoint is **POST-only** and requires the CSRF token generated with `csrf_token('dispatch')` (sent as the `_token` form field); the dashboard button submits this form. Requests with a missing or invalid token are redirected back with a danger flash message.
- `GET /update-aggregated-data`, `GET /render-listing-rows` — dashboard data helpers.

Runtime state is written under `var/`, including `var/proxies_stats.txt` (proxy success/failure counters) and `var/image_no_proxy_cooldown.txt`. Proxy refresh tooling is documented in `proxies/README.md`.

## Data model

Proxy management uses four Doctrine tables:

- `proxy_state` — per-proxy health, tier, counters, cooldown, and EWMA latency, keyed by normalized `host:port` (no credentials).
- `proxy_attempt` — append-only attempt log (target, outcome, latency, bytes) used for success rates and pruning.
- `premium_usage` — premium proxy traffic in bytes per target, summed by calendar month for budgeting.
- `premium_proxy` — configured premium proxies with the full URL encrypted at rest.

`premium_proxy` encryption uses libsodium via `App\Service\SecretBox`, keyed by the required `PREMIUM_PROXY_KEY` environment variable (base64-encoded 32 bytes). Set it in `.env.local` or the deployment environment; generate one with:

```bash
php -r 'echo base64_encode(random_bytes(32));'
```
