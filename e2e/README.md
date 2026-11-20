# End-to-end tests (real Pixelforge)

Playwright (TypeScript) tests that drive the running Docker stack through a real browser and talk to the **real** Pixelforge API with your **local** key. They are separate from `make test` (PHPUnit/Pest, fully faked) and have their own `package.json`.

## Running

```bash
make up        # the whole stack
make tunnel    # so Pixelforge webhooks reach the app
make e2e       # scenarios 1–10, 12, 13 and the money checks (~20 min)
```

Scenario 11 (polling fallback) needs the tunnel **stopped**, so it runs on its own:

```bash
make e2e-no-webhook          # with ngrok stopped; then start it again
make e2e ARGS=14-money       # re-check the money afterwards
```

`make e2e` runs the official Playwright image (`mcr.microsoft.com/playwright:v1.49.1-noble`) on the Compose network, so no Node is needed on the host. The browser reaches nginx as `http://web`, and the tests read the database (`postgres`) and call Pixelforge with the values from the app's `.env`. Pass extra Playwright arguments with `ARGS=...`.

Logins come from `database/seeders/DatabaseSeeder.php` (demo user for the scenarios, admin for the report). Scenario 12b registers a throwaway `…@example.test` account to test a $0 balance.

## Scenarios

| File | What it checks |
|---|---|
| `01-estimate` | live estimate updates; the docs' worked example max is exactly $0.467343750 |
| `02-happy-path` | Queued → Processing → Succeeded on History without reloading; image; price within the estimate |
| `03-fail` | `[fail]` → Failed, friendly message, `$0.00 — not charged` |
| `04-duplicate` | `[duplicate]` → one charge |
| `05-slow` | `[slow]` stays Processing, then succeeds |
| `06-blocked` | `[blocked]` → content-policy message, no Pixelforge id, no charge |
| `07-overloaded` | `[overloaded]` → "retrying", then a not-charged failure |
| `08-concurrency` | 5 at once → ≤ 3 active at Pixelforge, the rest wait, all succeed |
| `09-webhook-security` | fake signature → 400, 10-minute-old timestamp → 400 |
| `10-replay` | re-signed stored webhooks (succeeded twice, old processing) change nothing |
| `11-no-webhook` | without webhooks, reconcile still finishes a generation |
| `12-balance` | balance drops by exactly the charge; Generate disabled at $0, enabled after buying |
| `13-admin-report` | today's row shows ✓ against `GET /v1/usage` |
| `14-money` | DB-level money invariants and `GET /v1/usage` for today, to the nanodollar |

Each test records its evidence (ids, amounts) as annotations in `results/results.json` and prints it in the console.
