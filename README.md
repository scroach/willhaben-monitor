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

Runtime state is written under `var/`, including `var/proxies_stats.txt` (proxy success/failure counters) and `var/image_no_proxy_cooldown.txt`. Legacy Python refresh scripts are documented in `proxies/README.md`.

## Proxy refresh commands

The free-proxy refresh pipeline is available as Symfony commands that read and write proxy health directly to the database (`proxy_state` / `proxy_attempt` tables). They do **not** rewrite `.env`, `proxies.env`, or `proxies.json`.

```bash
# 1. Fetch the 9 public lists and insert new host:port candidates into proxy_state
bin/console app:proxies:fetch [--dry-run]

# 2. Neutral HTTPS CONNECT prefilter via https://api.ipify.org?format=json
bin/console app:proxies:check [--limit=2000] [--concurrency=60] [--max-seconds=300]

# 3. Verify up to 60 healthy candidates against willhaben search + image CDN
bin/console app:proxies:verify [--limit=60] [--workers=4] [--max-seconds=300]

# 4. Run fetch -> check -> verify in process
bin/console app:proxies:refresh [--skip-fetch] [--skip-check] [--skip-verify]
```

- `app:proxies:check` records `proxy_attempt` rows with `ProxyTarget::NEUTRAL` (`neutral`) and updates proxy health via `ProxyStateUpdater`; network failures move candidates to cooling/dead.
- `app:proxies:verify` uses the same willhaben search URL and `cache.willhaben.at/mmo/` image URL as the legacy scripts, records one attempt per target, and applies the classifier plus the legacy block markers.
- `RefreshProxiesMessage` is dispatched by the default scheduler daily at `02:00` server time, anchored with `RecurringMessage::every('1 day', ..., new \DateTimeImmutable('today 02:00'))`. The existing `FetchAllListingsMessage` jobs use interval-based `every('1 day')` triggers with no fixed clock hour, so the refresh job is anchored in the off-peak early morning window; adjust the start time in `src/Scheduler/DefaultScheduleProvider.php` if needed.
- No new environment variables are required; commands use the existing `DATABASE_URL`/Doctrine connection and the scheduler/messenger use `MESSENGER_TRANSPORT_DSN`. `App\Message\*` routing already sends `RefreshProxiesMessage` to the existing `async` transport.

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
