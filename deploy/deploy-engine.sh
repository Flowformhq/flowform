#!/usr/bin/env bash
# Deploy one engine image with a DB backup, health gate and automatic rollback.
# Usage (on the server, from the deploy directory): deploy-engine.sh <image-tag>
set -euo pipefail

TAG="${1:?usage: deploy-engine.sh <image-tag>}"
DEPLOY_DIR="${DEPLOY_DIR:-/opt/AWS/deploy/flowformhq}"
IMAGE_REPO="${IMAGE_REPO:-ghcr.io/flowformhq/flowform}"
HEALTH_URL="${HEALTH_URL:-https://demo.flowformhq.com/up}"
COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.prod.yml}"
CONTAINER="${CONTAINER:-flowform-engine}"
SERVICE="${SERVICE:-flowform-engine}"
HEALTH_TIMEOUT="${HEALTH_TIMEOUT:-120}"
KEEP_BACKUPS="${KEEP_BACKUPS:-10}"

cd "$DEPLOY_DIR"
mkdir -p backups
TS="$(date -u +%Y%m%d-%H%M%S)"

log() { printf '[deploy %s] %s\n' "$(date -u +%H:%M:%S)" "$*"; }
compose() { IMAGE_TAG="$1" docker compose -f "$COMPOSE_FILE" "${@:2}"; }
env_value() { sed -n "s/^$1=//p" .env | tail -n1 | tr -d '"'; }
pg() { docker run --rm -i --network "container:$CONTAINER" \
    -e PGHOST="$(env_value DB_HOST)" -e PGPORT="$(env_value DB_PORT)" \
    -e PGUSER="$(env_value DB_USERNAME)" -e PGPASSWORD="$(env_value DB_PASSWORD)" \
    -e PGDATABASE="$(env_value DB_DATABASE)" postgres:17-alpine "$@"; }

wait_healthy() {
    local waited=0 status
    while (( waited < HEALTH_TIMEOUT )); do
        status="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$CONTAINER" 2>/dev/null || echo missing)"
        [[ "$status" == healthy ]] && return 0
        sleep 5
        waited=$((waited + 5))
    done
    return 1
}

# The entrypoint migrates before it execs supervisord; wait for that so two migrations never overlap.
wait_started() {
    local waited=0
    while (( waited < HEALTH_TIMEOUT )); do
        [[ "$(docker inspect -f '{{.RestartCount}}' "$CONTAINER" 2>/dev/null)" == 0 ]] || return 1
        [[ "$(docker exec "$CONTAINER" cat /proc/1/comm 2>/dev/null)" == supervisord ]] && return 0
        sleep 2
        waited=$((waited + 2))
    done
    return 1
}

DB_CONNECTION="$(env_value DB_CONNECTION)"
DB_CONNECTION="${DB_CONNECTION:-sqlite}"

# 1. Remember what is running. An image that isn't from IMAGE_REPO (e.g. built by hand) gets a
#    local tag so the compose file can roll back to it.
PREVIOUS_IMAGE="$(docker inspect -f '{{.Config.Image}}' "$CONTAINER")"
if [[ "$PREVIOUS_IMAGE" == "$IMAGE_REPO:"* ]]; then
    PREVIOUS="${PREVIOUS_IMAGE#"$IMAGE_REPO:"}"
else
    PREVIOUS="pre-deploy-$TS"
    # Hand-built images predate the supervisor log-dir fix and only started with a compose
    # command override this compose file no longer has; add the dirs so a rollback can start.
    printf 'FROM %s\nRUN mkdir -p /var/log/supervisor /var/run\n' "$PREVIOUS_IMAGE" \
        | docker build -q -t "$IMAGE_REPO:$PREVIOUS" - >/dev/null
fi
if [[ "$PREVIOUS" == "$TAG" ]]; then
    log "$TAG is already running"
    exit 0
fi
log "running: $PREVIOUS_IMAGE (rollback tag $PREVIOUS); deploying: $TAG"

# 2. Back up the database. Abort before changing anything if this fails.
case "$DB_CONNECTION" in
    sqlite)
        BACKUP="backups/database-$TS-$PREVIOUS.sqlite"
        # VACUUM INTO gives a consistent copy even while the app is writing.
        docker exec "$CONTAINER" php -r '$f = "/data/predeploy-backup.sqlite"; is_file($f) && unlink($f); (new PDO("sqlite:/data/database.sqlite"))->exec("VACUUM INTO \"$f\"");'
        docker cp "$CONTAINER:/data/predeploy-backup.sqlite" "$BACKUP"
        docker exec "$CONTAINER" php -r 'unlink("/data/predeploy-backup.sqlite");'
        ;;
    pgsql)
        BACKUP="backups/database-$TS-$PREVIOUS.sql"
        pg pg_dump --clean --if-exists --no-owner > "$BACKUP"
        ;;
    *)
        log "unsupported DB_CONNECTION=$DB_CONNECTION; refusing to deploy without a backup"
        exit 1
        ;;
esac
if [[ ! -s "$BACKUP" ]]; then
    log "backup $BACKUP is empty; aborting"
    exit 1
fi
log "backup: $BACKUP ($(du -h "$BACKUP" | cut -f1))"
find backups -maxdepth 1 -name 'database-*' -printf '%T@ %p\n' | sort -rn \
    | tail -n +"$((KEEP_BACKUPS + 1))" | cut -d' ' -f2- | xargs -r rm -f --

rollback_failed() {
    log "ROLLBACK FAILED at: $1. Restore $DEPLOY_DIR/$BACKUP and image tag $PREVIOUS by hand (deploy/README.md)."
    exit 2
}

rollback() {
    log "FAILED: $1. Rolling back to $PREVIOUS and restoring $BACKUP"
    compose "$PREVIOUS" up -d --no-deps "$SERVICE" || rollback_failed "compose up $PREVIOUS"
    docker stop "$CONTAINER" >/dev/null || rollback_failed "docker stop"
    if [[ "$DB_CONNECTION" == sqlite ]]; then
        # docker cp would leave the file owned by root, and older images don't chown it on start.
        docker run --rm --network none -u root --volumes-from "$CONTAINER" \
            -v "$PWD/$BACKUP:/restore.sqlite:ro" --entrypoint sh "$IMAGE_REPO:$PREVIOUS" -c \
            'rm -f /data/database.sqlite-journal /data/database.sqlite-wal /data/database.sqlite-shm \
                && cp /restore.sqlite /data/database.sqlite && chown www-data:www-data /data/database.sqlite' \
            || rollback_failed "restoring the sqlite file"
    else
        docker start "$CONTAINER" >/dev/null || rollback_failed "docker start"
        pg psql -q -v ON_ERROR_STOP=1 < "$BACKUP" || rollback_failed "psql restore"
        docker stop "$CONTAINER" >/dev/null || rollback_failed "docker stop"
    fi
    docker start "$CONTAINER" >/dev/null || rollback_failed "docker start"
    if wait_healthy; then
        log "rolled back to $PREVIOUS and restored the database. The deploy of $TAG failed."
    else
        log "rolled back to $PREVIOUS, but it is NOT healthy. Check 'docker logs $CONTAINER' now."
    fi
    exit 1
}

# 3-4. Pull (tags are immutable, so only when missing) and start the new image.
if ! docker image inspect "$IMAGE_REPO:$TAG" >/dev/null 2>&1; then
    docker pull "$IMAGE_REPO:$TAG" || { log "cannot pull $IMAGE_REPO:$TAG; nothing changed"; exit 1; }
fi
compose "$TAG" up -d --no-deps "$SERVICE" || rollback "compose up"

# 5. Migrate. The entrypoint has already migrated by now; this surfaces any error here.
wait_started || rollback "container did not start (docker logs $CONTAINER)"
docker exec "$CONTAINER" php artisan migrate --force --no-interaction || rollback "migrations"

# 6. Caches, health gate, external check.
docker exec "$CONTAINER" php artisan optimize:clear --no-interaction >/dev/null || rollback "optimize:clear"
docker exec "$CONTAINER" php artisan optimize --no-interaction >/dev/null || rollback "optimize"
wait_healthy || rollback "container not healthy after ${HEALTH_TIMEOUT}s"
curl -fsS --max-time 10 -o /dev/null "$HEALTH_URL" || rollback "health check $HEALTH_URL"

# 8. Record success.
echo "$TAG" > .deployed-tag
log "OK: $IMAGE_REPO:$TAG is live (previous $PREVIOUS, backup $BACKUP)"
