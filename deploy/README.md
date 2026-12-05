# Engine deploys (demo.flowformhq.com)

`main` → **Release image** pushes `ghcr.io/flowformhq/flowform:<sha>` → **Deploy engine** waits for approval on the `production` environment → runs `deploy-engine.sh <sha>` on the server.

`deploy-engine.sh` backs up the database, starts the new image, migrates, waits for the container healthcheck and `https://demo.flowformhq.com/up`. On any failure it puts the previous image back and restores the backup. Backups go to `backups/` (newest 10 kept).

## One-time setup

On the server, as `deployer`, in `/opt/AWS/deploy/flowformhq`:

1. `.env`: start from `deploy/.env.example` (sqlite at `/data/database.sqlite`, a real `APP_KEY`).
2. GHCR access: if the `flowform` package is private, `docker login ghcr.io` once with a token that has `read:packages`. A public package needs nothing.
3. The workflow copies `deploy-engine.sh` and `docker-compose.prod.yml` here on every deploy. An older `docker-compose.yml` in the directory is no longer used; remove it after the first successful deploy so nobody starts the stack from it by mistake.

In GitHub (`Flowformhq/flowform` → Settings):

- Environment `production`: add required reviewers and restrict deployment branches to `main`.
- Environment secrets:
  - `PROD_HOST`: the server's address
  - `PROD_SSH_KEY`: a private key for `deployer`; use a dedicated key
  - `PROD_SSH_KNOWN_HOSTS`: output of `ssh-keyscan <host>`, checked against the server's real host key

## Deploy by hand

```bash
cd /opt/AWS/deploy/flowformhq
bash deploy-engine.sh <full-commit-sha>
```

or run **Deploy engine** from the Actions tab with `image_tag`.

## Roll back by hand

```bash
cd /opt/AWS/deploy/flowformhq
cat .deployed-tag                       # what is live
IMAGE_TAG=<previous-sha> docker compose -f docker-compose.prod.yml up -d --no-deps flowform-engine
# only if the database must go back too:
docker stop flowform-engine
docker cp backups/database-<ts>-<previous-sha>.sqlite flowform-engine:/data/database.sqlite
docker start flowform-engine
docker exec flowform-engine chown www-data:www-data /data/database.sqlite   # docker cp leaves it owned by root
```

The first automated deploy replaces the hand-built image. The script wraps it as `pre-deploy-<ts>`, adding the `/var/log/supervisor` dir it needs without the old `command:` override, so a rollback to it starts. Before that first deploy, set `QUEUE_CONNECTION=database` in `.env` (the server still has `sync`) so failed webhooks are retried.
