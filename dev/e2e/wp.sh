#!/usr/bin/env bash
# Run WP-CLI inside the e2e environment: dev/e2e/wp.sh plugin list
# Many calls in a row are four times faster in a container that stays (stop it afterwards):
#   docker compose --profile cli run -d --rm --name aitp-e2e-cli-keep --entrypoint sleep cli 7200
#   AITP_CLI=aitp-e2e-cli-keep node dev/e2e/scenarios.mjs …
if [ -n "$AITP_CLI" ]; then
	exec docker exec "$AITP_CLI" wp "$@"
fi
cd "$(dirname "$0")" && exec docker compose --profile cli run --rm -T cli wp "$@"
