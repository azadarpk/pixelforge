# Thin wrappers around docker compose. App: http://localhost:8080

.PHONY: setup up down logs shell migrate seed fresh test tunnel e2e e2e-no-webhook

# First run: copy .env, build, generate APP_KEY, start (migrates), seed.
setup:
	test -f .env || cp .env.example .env
	docker compose build
	@# key:generate inside a container can't write the host's .env, so print the key and write it here.
	@grep -q '^APP_KEY=base64:' .env || sed -i "s|^APP_KEY=.*|APP_KEY=$$(docker compose run --rm --no-deps -T app php artisan key:generate --show)|" .env
	docker compose up -d
	docker compose exec app php artisan db:seed --force

# Rebuild (assets and code are baked into the image) and start everything.
up:
	docker compose up -d --build

down:
	docker compose --profile tunnel down

logs:
	docker compose logs -f app queue scheduler web

shell:
	docker compose exec app sh

migrate:
	docker compose run --rm migrate

seed:
	docker compose exec app php artisan db:seed --force

# Drops every table. Asks first.
fresh:
	@read -p "This deletes all data in the Docker database. Continue? [y/N] " ok && [ "$$ok" = y ]
	docker compose exec app php artisan migrate:fresh --seed --force

test:
	docker compose --profile test run --rm --build tests

# Starts the ngrok service (profile "tunnel") and prints the webhook URL. Inspector: http://localhost:4040
# Free ngrok accounts allow one tunnel at a time, so reuse one that's already running.
tunnel:
	@url=$$(curl -s http://localhost:4040/api/tunnels | grep -o '"public_url":"[^"]*"' | head -1 | cut -d'"' -f4); \
	if [ -z "$$url" ]; then \
		grep -q '^NGROK_AUTHTOKEN=.\+' .env || { echo "Set NGROK_AUTHTOKEN in .env first (https://dashboard.ngrok.com/get-started/your-authtoken)."; exit 1; }; \
		docker compose --profile tunnel up -d ngrok; \
		for i in $$(seq 1 20); do \
			url=$$(curl -s http://localhost:4040/api/tunnels | grep -o '"public_url":"[^"]*"' | head -1 | cut -d'"' -f4); \
			[ -n "$$url" ] && break; sleep 1; \
		done; \
	fi; \
	if [ -z "$$url" ]; then echo "ngrok didn't start: docker compose --profile tunnel logs ngrok"; exit 1; fi; \
	echo "Tunnel: $$url"; \
	echo "Webhook URL for your local Pixelforge key: $$url/webhooks/pixelforge"

# End-to-end tests against the running stack and the REAL Pixelforge API (local key).
# Not part of `make test`. Needs `make up` and, for webhooks, `make tunnel`. See e2e/README.md.
# Runs in the Playwright image on the Compose network: the browser reaches nginx as http://web.
E2E_IMAGE = mcr.microsoft.com/playwright:v1.49.1-noble
E2E_RUN = docker run --rm --network $(notdir $(CURDIR))_default --env-file .env \
	-e E2E_BASE_URL=http://web -e HOME=/tmp -e npm_config_cache=/tmp/.npm \
	--user $$(id -u):$$(id -g) -v "$(CURDIR):/repo" -w /repo/e2e

e2e:
	$(E2E_RUN) $(E2E_IMAGE) sh -c 'npm ci --no-audit --no-fund && npx playwright test $(ARGS)'

# Scenario 11 only: stop the ngrok tunnel first so no webhook can arrive.
e2e-no-webhook:
	$(E2E_RUN) -e E2E_NO_WEBHOOK=1 $(E2E_IMAGE) sh -c 'npm ci --no-audit --no-fund && npx playwright test --grep @no-webhook $(ARGS)'
