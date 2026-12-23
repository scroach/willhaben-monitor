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

Runtime state is stored in the database (`proxy_state` and `proxy_attempt`). Debug HTTP logs are still written under `var/debug/`.

## Proxy refresh commands

The free-proxy refresh pipeline is available as Symfony commands that read and write proxy health directly to the database (`proxy_state` / `proxy_attempt` tables). They do **not** rewrite `.env`, `proxies.env`, or `proxies.json`. Run `bin/console app:proxies:refresh` once after deployment (and periodically via the scheduler) before scraping so the free proxy pool is populated.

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
- The `PROXIES` environment variable (in `.env`/`docker-compose.yml`) is legacy and is no longer read by the scraper. Proxy selection comes exclusively from `proxy_state`; an empty pool makes search fail with an error telling you to run `bin/console app:proxies:refresh`.

## Scraper proxy behavior

- **Search** uses `ProxySelector` over eligible free rows in `proxy_state` (tier `free`) and is bounded by `RetryBudget` (defaults: 5 attempts, 60 seconds). Every outcome is classified by `ProxyOutcomeClassifier`, applied to proxy health via `ProxyStateUpdater`, and persisted as a `proxy_attempt` row with target `willhaben_search`. Search **never** falls back to a direct connection.
- **Images** try the direct connection (tier 0) only while the direct cooldown is clear. Direct failures (including HTTP 403) set a fixed 1-hour cooldown in `proxy_state` on the synthetic row `proxy_url = 'direct'`, `source = 'direct'`, `tier = 'free'`. After that, up to `MAX_IMAGE_PROXY_ATTEMPTS` (3) distinct free proxies are tried via the selector, recording `willhaben_image` attempts. If all options are exhausted, that single image is logged and skipped.
- **Premium (tier 2) routing** is the last tier for both flows: search tries free proxies then one premium attempt; images try direct, then free proxies, then one premium attempt. Premium rows are never used to update `proxy_state` (there is no health state for them).

### ImmoScout24 retry helper

ImmoScout24 search and image requests use the shared `App\Proxy\RetryPolicy` helper (`src/Proxy/RetryPolicy.php`) for their retry/backoff and inter-request delays. 403/429 responses wait longer (`30s * attempt`) than other failures (`5s * attempt`), up to 3 attempts; sleep and randomness are injectable for tests. ImmoScout24 remains direct-only and does not use the proxy pool.

## Premium tier and budget guard

Premium routing is **disabled by default**. Enable it globally with `PREMIUM_PROXY_ENABLED=1` (read through `%env(bool:PREMIUM_PROXY_ENABLED)%`, default `0` in `config/services.yaml`; set it in `.env.local` or the deployment environment). The kill switch is checked before any `premium_proxy` / `premium_usage` query, so disabling premium causes no premium DB lookups and no premium requests. `PREMIUM_PROXY_KEY` is only needed once a premium proxy is actually used/added (the `SecretBox` dependency is lazy).

- **Monthly budget**: hard cap **0.45 GB decimal = 450,000,000 bytes**; warning logged at 80% = **360,000,000 bytes**. Month-to-date usage is summed from `premium_usage` for the calendar month in **Europe/Vienna**. Search reservations get **60%** (270,000,000 bytes) and image traffic **40%** (180,000,000 bytes; `direct_image` is grouped with images). `PremiumBudget` owns the pure cap/share math; `PremiumBudgetGuard` aggregates DB usage and per-call estimates.
- **Estimates**: median of the last 20 successful `proxy_attempt.bytes` for the same target group (search or image), falling back to **300,000 bytes** for search and **500,000 bytes** for images when there is no history. If the estimate would exceed the remaining total or share reservation, premium is skipped. Before a premium image body downloads, `Content-Length` is checked against remaining image share; an oversized image aborts before saving (when no `Content-Length` is sent, the estimate is used).
- **Byte accounting**: each premium attempt (success or failure) records `proxy_attempt` with `proxyHost` = the premium `host:port` and a `premium_usage` row with the bytes reported by Guzzle transfer stats (`on_stats` handler `size_download` + request body bytes). Free attempts also record transfer-stat bytes on `proxy_attempt.bytes`.
- **Credentials**: premium proxies live in `premium_proxy` with the full URL encrypted by `SecretBox`; decryption happens only while building the Guzzle `proxy` option for one request. Logs/errors carry only `host:port` and sanitized messages.

Add/manage premium rows from the **Proxies** page (**Premium** tab, "Add premium proxy" form) or with the CLI:

```bash
# Add/update one premium proxy (URL is encrypted at rest; note the URL argument may
# appear in shell history/process listings, so prefer the dashboard/DB/secrets tooling in production)
bin/console app:proxies:premium:add 'http://user:pass@premium.example.com:8080' [--label=...] [--disabled]

# Read-only budget/proxy report (no network)
bin/console app:proxies:premium:status
```

The proxy URL format is `[scheme://]user:password@host:port`:
- Accepted schemes are `http`, `https`, `socks5` and `socks5h`. The scheme is optional and defaults to `http://` (stored normalized, e.g. `user:pass@host:8080` becomes `http://user:pass@host:8080`).
- Usernames must not contain `:`, `@`, `/` or whitespace. Passwords must not contain `@`, `/` or whitespace; `:` is allowed after the first colon (the first colon separates username from password).
- The URL is encrypted at rest with `PREMIUM_PROXY_KEY` and never shown again after saving. The label is optional (max 100 characters).
- Saving requires `PREMIUM_PROXY_KEY` (base64-encoded 32 bytes). The app boots without it, but saving fails with a clear message and the dashboard shows a warning until it is configured. Examples: `user:password@gateway.example.com:7777`, `http://user:password@gateway.example.com:7777`, `socks5://user:password@host:1080`.

The `add` command and dashboard form derive `host_port` from the URL unless `--host-port host:port` is given and upsert by `host_port`. Premium selection is random among enabled rows; session stickiness across search pages is a follow-up.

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
