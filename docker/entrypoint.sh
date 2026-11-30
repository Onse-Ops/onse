#!/usr/bin/env sh
set -e

MODE="${CONTAINER_MODE:-app}"
echo "onse-ops: starting in ${MODE} mode"

# APP_KEY: production must set it explicitly (and back it up — it encrypts
# 2FA secrets and sessions). For local compose only, the app container can
# generate one into the shared storage volume for the other containers.
KEY_FILE="/app/storage/.app_key"
if [ -z "$APP_KEY" ]; then
	if [ "$APP_ENV" = "production" ]; then
		echo "APP_KEY is required in production" >&2
		exit 1
	fi
	if [ -f "$KEY_FILE" ]; then
		APP_KEY="$(cat "$KEY_FILE")"
	elif [ "$MODE" = "app" ]; then
		APP_KEY="$(php artisan key:generate --show)"
		echo "$APP_KEY" > "$KEY_FILE"
	else
		echo "waiting for APP_KEY from the app container..."
		while [ ! -f "$KEY_FILE" ]; do sleep 1; done
		APP_KEY="$(cat "$KEY_FILE")"
	fi
	export APP_KEY
fi

case "$MODE" in
	app)
		php artisan migrate --force
		# Idempotent: system roles + ADMIN_EMAIL owner (+ demo data when enabled).
		php artisan db:seed --force
		php artisan config:cache
		php artisan route:cache
		php artisan view:cache
		exec frankenphp run --config /etc/caddy/Caddyfile
		;;
	queue)
		exec php artisan queue:work --tries=3 --max-time=3600 --timeout=300
		;;
	scheduler)
		exec php artisan schedule:work
		;;
	*)
		echo "Unknown CONTAINER_MODE: ${MODE}" >&2
		exit 1
		;;
esac
