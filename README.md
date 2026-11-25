# Pixelforge image generation

A Laravel + Vue 3 + Inertia (TypeScript) app for the PromptEdit take-home. Users generate images through **Pixelforge**, an asynchronous, per-token-priced and deliberately unreliable image API. The app:

- shows the price range **before** submitting (calculated on the server from live Pixelforge pricing),
- records the **exact** cost after success: Pixelforge's cost + 25% markup, in integer nanodollars,
- never charges twice and never charges for failures,
- survives rate limits, concurrency limits, overloads and duplicate / out-of-order / early webhooks,
- has an admin report that reconciles our numbers with Pixelforge's `GET /v1/usage` to the nanodollar,
- has prepaid balances: each generation holds its maximum price and settles to the actual price.

## Reviewer accounts

| Role  | Email               | Password   |
| ----- | ------------------- | ---------- |
| Admin | `admin@example.com` | `password` |
| Demo  | `demo@example.com`  | `password` |

Both start with $5.00 of credits. The admin report is at `/admin/report` (also in the sidebar for admins). On production the passwords come from `ADMIN_PASSWORD` / `DEMO_PASSWORD` (required there; seeding fails without them).

## How to run

The system has five long-running parts: the web app (php-fpm + nginx), PostgreSQL, a **queue worker** and the **scheduler**, plus a tunnel when you want webhooks locally. Without the queue worker nothing is ever submitted to Pixelforge (generations stay "Queued"). Without the scheduler the polling fallback doesn't run, so a generation whose webhook was missed never finishes.

### Option A — Docker (recommended)

Requirements: Docker with the Compose plugin, `make` (`sudo apt install make` on Ubuntu) and, for webhooks, an [ngrok authtoken](https://dashboard.ngrok.com/get-started/your-authtoken).

```bash
cp .env.example .env
# edit .env: PIXELFORGE_API_KEY and PIXELFORGE_WEBHOOK_SECRET of your LOCAL Pixelforge key,
#            and NGROK_AUTHTOKEN for webhooks
make setup
```

`make setup` builds the images, writes an `APP_KEY` into `.env`, starts everything (the one-off `migrate` service runs the migrations) and seeds the reviewer accounts. Open http://localhost:8080 and log in as `demo@example.com` / `password`.

| Service     | What it does                                                        |
| ----------- | ------------------------------------------------------------------- |
| `postgres`  | PostgreSQL 16, data in the `pgdata` volume (survives restarts)      |
| `migrate`   | one-off `php artisan migrate --force`, exits with code 0            |
| `app`       | php-fpm                                                             |
| `web`       | nginx on http://localhost:8080                                      |
| `queue`     | `php artisan queue:work --tries=0` — **required**                   |
| `scheduler` | `php artisan schedule:work` (reconcile every minute) — **required** |
| `ngrok`     | profile `tunnel`, used by `make tunnel` (inspector on :4040)        |
| `tests`     | profile `test`, used by `make test`                                 |

| Command                      |                                                                                                |
| ---------------------------- | ---------------------------------------------------------------------------------------------- |
| `make up`                    | rebuild and start; code and assets are baked into the image, so run it after every code change |
| `make down`                  | stop everything (the database volume is kept)                                                  |
| `make logs`                  | follow app, queue, scheduler and web logs                                                      |
| `make shell`                 | shell in the app container                                                                     |
| `make migrate` / `make seed` | run migrations / seed again                                                                    |
| `make fresh`                 | drop all tables, migrate and seed (asks first)                                                 |
| `make test`                  | run the test suite in a container (SQLite in memory, no network)                               |
| `make tunnel`                | start the `ngrok` service and print the webhook URL                                            |

For fast day-to-day coding with hot reload, use Option B.

### Option B — native

Requirements: PHP 8.3+, Composer, Node 22+, PostgreSQL.

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
# edit .env: DB_HOST=127.0.0.1 and your PostgreSQL credentials, APP_URL=http://localhost:8000,
#            LOG_CHANNEL=stack, and the two PIXELFORGE_* secrets
php artisan migrate --seed
```

Then, in separate terminals:

```bash
composer run dev                  # app + Vite on http://localhost:8000
php artisan queue:work --tries=0  # REQUIRED: submissions run in a queued job
php artisan schedule:work         # REQUIRED: runs generations:reconcile every minute
ngrok http 8000                   # only for webhooks
```

`--tries=0` is intentional: the submit job bounds itself with `retryUntil()` and its own attempt cap (see below), so the worker must not cut it off after a fixed number of releases.

### Receiving webhooks locally

Pixelforge can't call `localhost`, so expose the app through ngrok and point your **local** API key's webhook URL at it:

```bash
# once: NGROK_AUTHTOKEN=<your token> in .env
make tunnel   # starts the ngrok service (or reuses a running ngrok) and prints the webhook URL
```

Natively, run `ngrok http 8000` instead.

1. Copy the `https://….ngrok-free.app/webhooks/pixelforge` URL that `make tunnel` prints (also shown at http://localhost:4040).
2. Pixelforge dashboard → your **local** key → webhook URL: `https://<id>.ngrok-free.app/webhooks/pixelforge`.
3. Press "Send test event": the dashboard should show a 2xx.

The free ngrok URL changes every time ngrok restarts, so update the dashboard after each restart. Without a tunnel everything still works, just slower: the reconcile command polls generations that have been quiet for 2 minutes.

### Environment variables

| Variable                                    | Purpose                                                     |
| ------------------------------------------- | ----------------------------------------------------------- |
| `PIXELFORGE_BASE_URL`                       | `https://pixelforge.promptedit.dev/v1`                      |
| `PIXELFORGE_API_KEY`                        | API key for **this environment**                            |
| `PIXELFORGE_WEBHOOK_SECRET`                 | `whsec_…` secret of the same key                            |
| `QUEUE_CONNECTION`                          | `database`                                                  |
| `DB_*`                                      | PostgreSQL; Docker defaults point at the `postgres` service |
| `LOG_CHANNEL`                               | `stderr` in Docker so `make logs` shows job activity        |
| `ADMIN_PASSWORD`, `DEMO_PASSWORD`           | seeded passwords; default `password`, required on production |

Every variable is listed with a comment in `.env.example`.

The app timezone is fixed to `UTC` in `config/app.php`; all stored timestamps are UTC.

Use **one Pixelforge API key per environment** (local and production). Each key has its own webhook URL and signing secret, and `GET /v1/usage` reports per key, so production's admin report can match Pixelforge exactly without local test traffic mixed in.

## Deployment

Any host with PHP 8.3, a database, a queue worker and the scheduler works. Laravel Cloud is the simplest (it builds the app itself and does not use the Dockerfile):

1. PostgreSQL database; set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, `QUEUE_CONNECTION=database` and the three `PIXELFORGE_*` variables for a **production** API key.
2. Build: `composer install --no-dev --optimize-autoloader && npm ci && npm run build`.
3. Deploy: `php artisan migrate --force` (first deploy: `php artisan db:seed --force`).
4. Enable a queue worker (`php artisan queue:work --tries=0`) and the scheduler.
5. In the Pixelforge dashboard, set the production key's webhook URL to `https://<domain>/webhooks/pixelforge` and press "Send test event" (expect 2xx).

Alternatively, any VPS or container host can run the same `docker-compose.yml`: put HTTPS in front (e.g. Caddy or the host's load balancer — proxies are trusted), and set `APP_URL` to the public https URL, `APP_ENV=production` and `APP_DEBUG=false`.

Deployed app: _add the URL here_.

### Deploy to Render (free)

`render.yaml` is a Render Blueprint: one free web service built from `Dockerfile.render` and one free PostgreSQL database. Render's free plan has no background workers, so that image runs nginx, php-fpm, the queue worker and the scheduler together under supervisord, tuned for 512 MB (php-fpm `ondemand` with at most 4 workers, `queue:work --memory=128`, 64 MB opcache). On boot its entrypoint caches config/routes/views, runs `migrate --force` and, with `SEED_ON_BOOT=true`, `db:seed --force` (it only creates missing accounts, so it is safe on every boot). The Compose setup and `Dockerfile` are unchanged.

1. Push the repository to GitHub. In Render: **New → Blueprint**, pick the repository; Render reads `render.yaml`.
2. Enter the `sync: false` values when asked:
   - `APP_KEY`: output of `docker compose run --rm --no-deps app php artisan key:generate --show` (or `php artisan key:generate --show`).
   - `APP_URL`: `https://<service-name>.onrender.com` (shown on the service page; update it after the first deploy if the name differs).
   - `PIXELFORGE_API_KEY`, `PIXELFORGE_WEBHOOK_SECRET`: a **production** Pixelforge key, not the local one.
   - `ADMIN_PASSWORD`, `DEMO_PASSWORD`: passwords for the two seeded accounts.
3. Wait for the deploy; the health check is `/up`. Logs of all four processes are in the service's **Logs** tab.
4. In the Pixelforge dashboard set the production key's webhook URL to `https://<service-name>.onrender.com/webhooks/pixelforge` and press "Send test event" (expect 2xx).

Free-plan caveats:

- **Cold starts.** The service sleeps after 15 minutes without HTTP traffic; the next request takes about a minute while the container boots. While it sleeps the queue worker and scheduler sleep too. Webhooks that arrive during that time wake it (or fail and are retried by Pixelforge), and the reconcile job polls anything still unfinished once it is awake, so no generation is lost or double-charged — only delayed.
- **The free PostgreSQL database expires after 30 days** (Render deletes it unless upgraded). Recreate it and redeploy; migrations and seeding run on boot.

## Tests and checks

```bash
make test                 # in Docker; or natively:
php artisan test          # Pest; Http::fake() everywhere, never hits the network
./vendor/bin/pint         # PHP formatting
npm run build             # front-end build (also regenerates Wayfinder routes)
npm run types:check       # vue-tsc
npm run check             # lint + format check
```

Highlights: the docs' worked example (`373875000` provider / `467343750` user, exact integers), the usage example (`169080000`), Unicode prompt counting, markup rounding, every Pixelforge error code, the submit job's retry/give-up paths, all the webhook scenarios (valid, bad signature, stale, missing header, tampered body, same event twice, two different `succeeded` events, `succeeded` then `processing`, arrival while still `submitting`, `ping`, processing failure → 500 and rollback), the reconcile command, the admin report's day boundaries and match/mismatch, and balance-equals-ledger after every billing test.

End-to-end tests against the running stack and the **real** Pixelforge API (Playwright, in `e2e/`, not part of `make test`): `make e2e`, plus `make e2e-no-webhook` with the tunnel stopped. See [e2e/README.md](e2e/README.md).

## Architecture

### Money

- **All money is an integer number of nanodollars** (`BIGINT`, 1 USD = 1,000,000,000) in the database and in PHP. Columns end in `_nano`. No floats anywhere in the money path, and no money arithmetic in JavaScript: the server sends formatted strings.
- `App\Support\Nanodollars` converts exact USD decimal strings to nanodollars (refusing anything below a nanodollar) and formats them (4 decimals for users with the exact 9-decimal value in a tooltip, 9 decimals in the admin report). Ranges round outwards — the minimum down, the "at most" maximum up — and balances round down, so a displayed limit is never more optimistic than the real one.
- `App\Services\Pricing\CostCalculator` is the only place that turns tokens into money, using `brick/math`:
    - `estimate()` — text tokens from the **Unicode** character count, `e = ceil(chars / 4)`, range `floor(e × 0.85)` … `ceil(e × 1.15)`; image tokens `765 × refs`; output from the size/quality table; reasoning min…max. All of these come from `GET /v1/pricing` (cached 10 minutes, with a "last known good" copy if Pixelforge is down; with no copy at all we refuse to estimate rather than guess).
    - `actualCost(usage, rates)` — `Σ tokens × rate / 1,000,000`, using **the generation's own `rates`**, never current pricing. It asserts the result is a whole number of nanodollars.
    - `withMarkup()` — `× 1.25`, rounded **up** only when not already exact. This is the only rounding in the money path.
- `App\Services\Billing\Ledger` is the only writer of `ledger_entries` and `users.balance_nano`. Every write locks the user row, refuses a second entry of the same type for the same generation, and is backed by a `UNIQUE (generation_id, type)` index.

### Generation lifecycle

```
           CreateGeneration                SubmitGenerationToPixelforge            webhooks / reconcile
user ──▶ validate, estimate, ──commit──▶  POST /v1/generations                  ──▶ ApplyGenerationSnapshot
         insert row (submitting),          Idempotency-Key = uuid                     (the only status writer)
         reserve max price                 metadata.local_id = uuid
```

Statuses only move forward: `submitting 0 < queued 1 < processing 2 < succeeded 3 = failed 3`. `submitting` is local only and is shown as "Queued — waiting for a free slot at Pixelforge".

**`App\Actions\ApplyGenerationSnapshot`** is the single code path that changes status. The webhook, the submit job (202 or an idempotent replay) and the poller all hand it a Pixelforge generation object. Inside one transaction it locks the generation row, ignores anything that isn't a forward move, stores Pixelforge's own timestamps, and:

- on the transition **into `succeeded`**: stores usage, computes provider cost and charge, releases the reservation and writes the charge;
- on `failed`: sets cost and charge to 0 and releases the reservation.

Because the charge happens only on the transition into `succeeded`, under a row lock, with a unique ledger index behind it, two racing duplicate webhooks can't charge twice.

**Submission** (`SubmitGenerationToPixelforge`) sends only the documented parameters, with the generation's UUID as both the `Idempotency-Key` and `metadata.local_id` (metadata values are strings). Errors are handled by code:

| Response                                                                      | Action                                                                                 |
| ----------------------------------------------------------------------------- | -------------------------------------------------------------------------------------- |
| 202 (or replay)                                                               | apply as a snapshot                                                                    |
| `overloaded`, `rate_limit_exceeded`, timeouts, connection errors, unknown 5xx | retry: `max(Retry-After, 2^n s capped at 60) + jitter`, same key, at most 8 attempts   |
| `concurrency_limit_exceeded`                                                  | wait for a slot (`Retry-After` + jitter) for up to 10 minutes; doesn't use up attempts |
| `daily_limit_exceeded`, `content_policy_violation`                            | fail immediately with a friendly message, not charged                                  |
| `validation_failed`, `idempotency_key_reused`, `invalid_api_key`              | fail and log loudly (these mean a bug or a bad key)                                    |

**Webhooks** (`POST /webhooks/pixelforge`, outside the `web` middleware group, so no session, CSRF or auth): the signature is verified against the raw body (`HMAC-SHA256("{t}.{body}")`, `hash_equals`, 300 s tolerance) before anything is decoded. Then, in one transaction, the event is inserted into `webhook_events` (`UNIQUE event_id`; a duplicate inserts nothing and returns 200) and the snapshot is applied. If applying throws, the event row rolls back too and we return 500 so Pixelforge retries. The generation is found by Pixelforge id **or** by `metadata.local_id`, because a webhook can arrive before our create request has returned.

**Reconcile** (`php artisan generations:reconcile`, every minute, `withoutOverlapping`): generations in `queued`/`processing` that haven't changed for 2 minutes are fetched with `GET /v1/generations/{id}` and applied; `submitting` rows that haven't been touched for 2 minutes (the job touches its row on every try) get their submit job re-dispatched — safe because the key is reused. Submissions we gave up on without learning a Pixelforge id (timeouts, crashes) in the last 2 hours are looked for in `GET /v1/generations` (newest first, at most 3 pages) by `metadata.local_id`; a match is applied as a snapshot, so a generation Pixelforge created anyway is charged even if its webhooks were lost. At most 20 API calls per run, and it stops early on a rate limit.

### Admin report

Succeeded generations grouped by the **UTC date of `completed_at`** (Pixelforge's timestamp, not when we heard about it), because Pixelforge bills on the day a generation completes. Sums are done in SQL on bigint columns. Each day is compared with `GET /v1/usage` for the same range (cached 60 s; the range is capped at 92 days, Pixelforge's limit): ✓ when both the cost (to the nanodollar) and the count match, otherwise ✗ with the difference.

### Front end

Pages in `resources/js/pages`: `Generations/Create.vue` (form, live Unicode character counter, reference URL rows, debounced server estimate via `useEstimate`), `Generations/Index.vue` (history; Inertia partial reloads every 3 s while anything is unfinished, stopped when everything is final), `Credits/Index.vue`, `Admin/Report.vue`. Components never calculate money — they display the strings the server sends.

## Decisions and trade-offs

- **Integer nanodollars, not decimal columns.** Pixelforge's smallest price step is $0.000001, so nanodollars are exact with 1000× headroom, fit in a `BIGINT`, behave identically in every database and in PHP integers, and make "assert exact integers" tests trivial.
- **Markup rounds up (`ceil`), and only once.** With current rates `× 1.25` is always exact. If it ever isn't, rounding up means we never charge less than cost + 25%, and by at most one nanodollar more.
- **A provider cost that isn't a whole nanodollar throws.** Pixelforge says costs are exact; silently rounding would hide a problem. The webhook returns 500 (Pixelforge retries) and the error is reported. If Pixelforge ever priced below $0.000000001 we'd move to a finer unit.
- **Estimate shows a range; the balance check reserves the maximum.** The real text and reasoning token counts are only known afterwards. Holding the maximum guarantees that concurrent generations can't overspend; the difference is released on success, everything on failure.
- **One code path for status changes.** Webhooks, the submit job and the poller can all race; funnelling them through `ApplyGenerationSnapshot` with a row lock and a forward-only rank makes ordering irrelevant.
- **Webhooks are processed synchronously, in one transaction.** It's a few DB queries, well within Pixelforge's 10 s. Queueing would mean acknowledging events we might then fail to process; doing it inline lets a failure return 500 so Pixelforge redelivers.
- **Duplicates are detected with `insertOrIgnore` (`ON CONFLICT DO NOTHING`).** Catching a unique-violation exception would abort the surrounding transaction on PostgreSQL.
- **Ambiguous failures.** A timeout may have created the generation at Pixelforge. If we give up without ever learning a Pixelforge id, the row is `failed` with `error_source = submission`, and a later Pixelforge snapshot (webhook) is still allowed to move it forward — otherwise Pixelforge could bill us for something we never charged. The reservation was already returned at that point, so this rare case can take a balance slightly below zero; we prefer charging what Pixelforge actually billed.
- **Waiting for a concurrency slot doesn't count as a failed attempt.** It's normal under load (3 concurrent per account), so it gets a 10-minute time budget instead of the 8-attempt cap.
- **"No job in flight" = the row hasn't been touched for 2 minutes.** The submit job touches its row on every try, so the reconcile command can re-dispatch stalled submissions without tracking job ids. A duplicate job is harmless (same key; it exits if the row is no longer `submitting`).
- **Pricing unavailable → refuse, don't guess.** The estimate falls back to the last pricing we fetched; if we never fetched any, the user gets "prices unavailable, nothing was submitted, you were not charged".
- **Per-token-type prices in the breakdown are each rounded up separately**, so they may not add up to the total by a nanodollar or so; the total is computed from the summed provider cost, exactly like the real charge.
- **Fake credit packs ($1 / $5 / $10).** No payment provider; a purchase is just a `purchase` ledger entry. Seeded accounts start with $5; new sign-ups start at $0 and buy a pack.
- **Starter-kit features trimmed** to registration and password confirmation (no 2FA, passkeys or email verification) to keep the auth surface small.
- **Polling, not WebSockets,** for live status: simple, no extra infrastructure, and it stops as soon as everything is final.
- **PostgreSQL everywhere except tests.** Docker runs PostgreSQL 16 so local behaviour (row locks, `ON CONFLICT`, `SUM` on bigint) matches production. Tests use in-memory SQLite for speed; `lockForUpdate()` is a no-op there, which is fine because SQLite serialises writers anyway.
- **A production-like Docker image.** Dependencies and built assets are baked in and opcache never re-checks files, so `make up` rebuilds after changes; the native setup is for hot-reload development. Migrations run only in the one-off `migrate` service, never on app/queue/scheduler startup, so scaled or restarted workers can't race on schema changes. php-fpm is configured with `clear_env = no`, otherwise it hides the container's environment (database and Pixelforge settings) from PHP.
- **ngrok is an opt-in Compose service (profile `tunnel`).** It's only needed for local webhooks and needs a personal authtoken, so plain `make up` doesn't start it. `make tunnel` reuses an ngrok that's already running, because free accounts allow one tunnel at a time.
- **Unexpected exceptions in the submit job** (as opposed to Pixelforge errors) are retried at most 3 times with a 10/30/60 s backoff, then the generation fails as an ambiguous submission failure (which reconcile can still rescue).
- **A `succeeded` snapshot without full usage or rates is rejected**, not charged as $0: the webhook answers 500 and Pixelforge redelivers.
- **A `vue-tsc` quirk:** a static attribute containing `//` inside a `v-for` makes vue-tsc 3.3 lose the loop variables, so `ReferenceImagesInput` binds its placeholder from a constant.

## Known limitations

- Images aren't copied: Pixelforge's signed URLs expire 24 h after completion, after which the history shows "Image expired".
- A generation that we failed locally _without_ a Pixelforge id is only searched for during 2 hours and within the 300 newest Pixelforge generations; after that only a webhook can still rescue it.
- Live updates poll every 3 seconds; with many open tabs, broadcasting (e.g. Laravel Reverb) would be better.
- No per-user rate limiting on submissions beyond the balance check and the estimate endpoint's `throttle:120,1`.
- Reconciliation mismatches are only visible in the admin report; there's no alerting.
