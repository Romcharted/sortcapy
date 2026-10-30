#!/usr/bin/env bash
#
# SortCapy — Claude Code cloud session setup.
#
# Makes wp-env work inside a Claude Code cloud container, where:
#   1. anonymous pulls from Docker Hub are rate-limited (HTTP 429), and
#   2. outbound HTTPS from containers is intercepted by the sandbox proxy,
#      whose CA certificate the stock images do not trust.
#
# What it does (cloud sessions only):
#   - starts the Docker daemon if it is not running;
#   - pulls the images wp-env needs from mirror.gcr.io (Google's Docker Hub
#     mirror), adds the sandbox CA to the WordPress images, and tags them with
#     their Docker Hub names so wp-env uses the local copies;
#   - seeds Composer's cache with the packages of composer.lock, rebuilt with
#     git (allowed by the sandbox proxy) because the GitHub API that serves
#     Composer's downloads is refused (tools/cloud/seed-composer-cache.php);
#   - runs Apache as www-data (it refuses root) with a shared umask;
#   - lets WP-CLI run as root in the CLI image (the cloud container is root);
#   - writes .wp-env.override.json and .wp-env.test.override.json (git-ignored)
#     that map a must-use plugin telling WordPress' HTTP API to trust that CA.
#
# It never runs locally or in CI: it exits immediately unless it detects a
# Claude Code cloud container, and always exits when CI or GITHUB_ACTIONS is set.
# It contains no secret. Usage:
#
#   bash tools/cloud/setup.sh                # images + override files
#   bash tools/cloud/setup.sh --images-only  # images only (environment setup script)
#
set -euo pipefail

CA_BUNDLE="/root/.ccr/ca-bundle.crt"
MIRROR="mirror.gcr.io/library"
LABEL="org.sortcapy.cloud-ca"

log() { printf '[sortcapy cloud] %s\n' "$*"; }

if [[ -n "${CI:-}" || -n "${GITHUB_ACTIONS:-}" ]]; then
	exit 0
fi
if [[ "${CLAUDE_CODE_REMOTE:-}" != "true" && ! -f "$CA_BUNDLE" ]]; then
	exit 0
fi
if [[ ! -f "$CA_BUNDLE" ]]; then
	log "Cloud session detected but $CA_BUNDLE is missing; nothing to do."
	exit 0
fi


ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
IMAGES_ONLY=0
[[ "${1:-}" == "--images-only" ]] && IMAGES_ONLY=1

# --- 0. Composer (cache of this container only) -------------------------------
if command -v composer >/dev/null 2>&1 && [[ -f "$ROOT/composer.lock" ]]; then
	export COMPOSER_ALLOW_SUPERUSER=1
	php "$ROOT/tools/cloud/seed-composer-cache.php"
	log "Composer cache seeded from git."
fi

# --- 1. Docker daemon -------------------------------------------------------
if ! docker info >/dev/null 2>&1; then
	log "Starting the Docker daemon…"
	nohup dockerd >/tmp/sortcapy-dockerd.log 2>&1 &
	for _ in $(seq 1 60); do
		docker info >/dev/null 2>&1 && break
		sleep 1
	done
	docker info >/dev/null 2>&1 || { log "dockerd did not start, see /tmp/sortcapy-dockerd.log"; exit 1; }
fi

# --- 2. Images ----------------------------------------------------------------
PHP_VERSION="$(node -p "require('$ROOT/.wp-env.json').phpVersion || ''" 2>/dev/null || true)"
PHP_VERSION="${PHP_VERSION:-8.3}"
# Bump IMAGE_REVISION when the Dockerfile below changes, to force a rebuild.
IMAGE_REVISION=4
CA_HASH="$(sha256sum "$CA_BUNDLE" | cut -c1-16)-r$IMAGE_REVISION"

BUILD_DIR="$(mktemp -d)"
trap 'rm -rf "$BUILD_DIR"' EXIT
cp "$CA_BUNDLE" "$BUILD_DIR/sandbox-ca.crt"

# Entry point added to both WordPress images. wp-env runs containers as the
# host user, which is root in the cloud: Apache refuses to serve as root, so it
# is switched to www-data, and a shared umask plus writable wp-content let
# root (WP-CLI) and www-data (Apache) write the same files.
cat >"$BUILD_DIR/cloud-entrypoint.sh" <<'ENTRYPOINT'
#!/bin/sh
umask 0000
if [ "${APACHE_RUN_USER:-}" = "#0" ]; then
	export APACHE_RUN_USER=www-data APACHE_RUN_GROUP=www-data
fi
if [ "$(id -u)" = "0" ] && [ -d /var/www/html/wp-content ]; then
	chmod a+rwx /var/www/html/wp-content
	# Folders WordPress writes to from wp-admin (uploads, plugin and theme
	# installs, language packs, updates). Not recursive for plugins/themes:
	# they contain the repository mounted from the host.
	mkdir -p /var/www/html/wp-content/uploads /var/www/html/wp-content/upgrade /var/www/html/wp-content/languages
	chmod a+rwx /var/www/html/wp-content/plugins /var/www/html/wp-content/themes
	chmod -R a+rwX /var/www/html/wp-content/uploads /var/www/html/wp-content/upgrade /var/www/html/wp-content/languages
	[ -f /var/www/html/wp-content/debug.log ] && chmod a+rw /var/www/html/wp-content/debug.log
fi
exec docker-entrypoint.sh "$@"
ENTRYPOINT

# Adds the sandbox CA to an image and tags the result with its Docker Hub name.
with_ca() {
	local image="$1"
	if [[ "$(docker image inspect -f "{{ index .Config.Labels \"$LABEL\" }}" "$image" 2>/dev/null || true)" == "$CA_HASH" ]]; then
		log "$image already prepared."
		return
	fi
	log "Preparing $image from $MIRROR…"
	docker pull -q "$MIRROR/$image" >/dev/null
	cat >"$BUILD_DIR/Dockerfile" <<DOCKERFILE
FROM $MIRROR/$image
USER root
COPY sandbox-ca.crt /usr/local/share/ca-certificates/sandbox-ca.crt
RUN (command -v update-ca-certificates >/dev/null && update-ca-certificates >/dev/null 2>&1) || true; \
    grep -q "\$(sed -n 2p /usr/local/share/ca-certificates/sandbox-ca.crt)" /etc/ssl/certs/ca-certificates.crt 2>/dev/null \
      || cat /usr/local/share/ca-certificates/sandbox-ca.crt >> /etc/ssl/certs/ca-certificates.crt; \
    if [ -f /etc/ssl/cert.pem ] && [ ! -L /etc/ssl/cert.pem ]; then cat /usr/local/share/ca-certificates/sandbox-ca.crt >> /etc/ssl/cert.pem; fi
COPY cloud-entrypoint.sh /usr/local/bin/sortcapy-cloud-entrypoint.sh
RUN chmod +x /usr/local/bin/sortcapy-cloud-entrypoint.sh
ENTRYPOINT ["/usr/local/bin/sortcapy-cloud-entrypoint.sh"]
LABEL $LABEL=$CA_HASH
DOCKERFILE
	# The cloud container runs as root, so wp-env runs WP-CLI as root: allow it.
	# The CLI image runs as www-data by default; restore it after our root step.
	if [[ "$image" == wordpress:cli* ]]; then
		printf 'ENV WP_CLI_ALLOW_ROOT=1\nUSER www-data\nCMD ["wp", "shell"]\n' >>"$BUILD_DIR/Dockerfile"
	else
		printf 'CMD ["apache2-foreground"]\n' >>"$BUILD_DIR/Dockerfile"
	fi
	docker build -q -t "$image" "$BUILD_DIR" >/dev/null
}

# Images without outbound HTTPS needs are only mirrored.
mirror_only() {
	local image="$1"
	if docker image inspect "$image" >/dev/null 2>&1; then
		log "$image already present."
		return
	fi
	log "Pulling $image from $MIRROR…"
	docker pull -q "$MIRROR/$image" >/dev/null
	docker tag "$MIRROR/$image" "$image"
}

with_ca "wordpress:php$PHP_VERSION"
with_ca "wordpress:cli-php$PHP_VERSION"
mirror_only "mariadb:lts"
mirror_only "phpmyadmin:latest"

[[ $IMAGES_ONLY -eq 1 ]] && { log "Images ready."; exit 0; }

# --- 3. wp-env override files (git-ignored) ------------------------------------
write_override() {
	local file="$ROOT/$1"
	if [[ -f "$file" ]] && ! grep -q "sortcapy-cloud-ca" "$file"; then
		log "$1 exists and was not written by this script; leaving it untouched."
		return
	fi
	cat >"$file" <<JSON
{
	"mappings": {
		"wp-content/mu-plugins/sortcapy-cloud-ca.php": "./tools/cloud/sortcapy-cloud-ca.php"
	}
}
JSON
	log "Wrote $1."
}
write_override ".wp-env.override.json"
write_override ".wp-env.test.override.json"
write_override ".wp-env.zip.override.json"

log "Cloud setup done."
