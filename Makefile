# Thin wrappers around docker compose. App: http://localhost:8080

.PHONY: setup up down logs shell migrate seed fresh test tunnel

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
	docker compose down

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

# Runs on the host (ngrok installed locally), not in Docker. Inspector: http://localhost:4040
# Free ngrok accounts allow one tunnel at a time, so reuse one that's already running.
tunnel:
	@url=$$(curl -s http://localhost:4040/api/tunnels | grep -o '"public_url":"[^"]*"' | head -1 | cut -d'"' -f4); \
	if [ -n "$$url" ]; then \
		echo "ngrok is already running: $$url"; \
		echo "Webhook URL for your local Pixelforge key: $$url/webhooks/pixelforge"; \
	else \
		ngrok http 8080; \
	fi
