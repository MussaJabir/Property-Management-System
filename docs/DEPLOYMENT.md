# PMS — Production Deployment Runbook

Demo deployment to AlmaLinux 10 on Oracle Cloud (KVM, 1 GB RAM, 2 vCPU).
Treat this as the **demo-grade** setup. Once the client commits, move to a
4–8 GB VPS and re-enable Horizon + Meilisearch + Reverb.

## Architecture (current box)

```
client browser
      │ HTTPS
      ▼
host nginx (existing — already serving lms.bjptechnologies.co.tz)
      │   pms.bjptechnologies.co.tz block proxies to ↓
      │   http://127.0.0.1:9080
      ▼
PMS app container  (in-container nginx → php-fpm)
   ├── pgsql container  (Postgres 16)
   ├── redis container  (Redis 7, 50 MB cap)
   └── scheduler container  (php artisan schedule:run loop)
```

**Deliberately NOT running on the 1 GB box** (re-enable on bigger host):
- Horizon worker — notifications are sync, no queue worker needed yet
- Meilisearch — use Postgres `ilike` for search
- Reverb websockets — no real-time features in demo

**Now enabled (RAM upgraded — 2026-06-18):**
- Browsershot/Chromium — PDF generation for receipts, invoices, leases, reports. The runtime image bundles Node + the Alpine `chromium` package; Puppeteer targets it via `PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium-browser`. The `app` service gets `shm_size: 256m` and its memory limit was raised 350M → 1024M to fit a render. Image is ~400 MB larger.

## One-time host prep

```bash
# Copy and run the bootstrap script
scp docker/server-bootstrap.sh opc@40.233.127.121:~
ssh opc@40.233.127.121 'chmod +x ~/server-bootstrap.sh && ~/server-bootstrap.sh'

# Log out and back in so the docker group membership takes effect
ssh opc@40.233.127.121
docker run --rm hello-world   # sanity check
```

The script:
- Installs Docker Engine + Compose plugin
- Adds `opc` to the `docker` group
- Creates `/opt/pms` working directory
- Generates `~/.ssh/gha_pms_deploy` keypair, appends the public half to `~/.ssh/authorized_keys`

## GitHub repository secrets

Settings → Secrets and variables → Actions → New repository secret:

| Secret | Value |
|---|---|
| `PROD_SSH_HOST` | `40.233.127.121` |
| `PROD_SSH_USER` | `opc` |
| `PROD_SSH_KEY` | contents of `~/.ssh/gha_pms_deploy` on the server (the PRIVATE key) |
| `GHCR_READ_TOKEN` | a PAT with `read:packages` scope (only needed if the GHCR image is private) |

## DNS + SSL

1. Add an A record: `pms.bjptechnologies.co.tz → 40.233.127.121`
2. Wait for propagation (`dig pms.bjptechnologies.co.tz +short` returns the IP)
3. Drop the nginx block and provision a cert:

```bash
# Place the server block (cert paths will be rewritten by certbot)
sudo cp /opt/pms/repo/docker/nginx-pms.conf /etc/nginx/conf.d/pms.conf
sudo nginx -t   # syntax check
# Don't reload nginx yet — the ssl_certificate path doesn't exist

sudo certbot --nginx -d pms.bjptechnologies.co.tz
# Certbot writes the cert AND rewrites the ssl_* paths in pms.conf

sudo systemctl reload nginx
```

Cert auto-renewal runs from the existing certbot timer — no extra setup.

## /opt/pms/.env

The deploy workflow expects this file to exist on the server with all
production secrets. Create it once:

```bash
ssh opc@40.233.127.121
cd /opt/pms
cp /path/to/your/repo/docker/.env.production.example .env
nano .env   # fill in real secrets
chmod 600 .env
```

> **Security:** keep `APP_DEBUG=false` in production (the app also forces it off
> as a safety net so a misconfigured server can never leak stack traces or
> Ignition). Set `NEXTSMS_TOKEN` (and `NEXTSMS_CALLBACK_SECRET`) to send SMS
> through NextSMS — optional; email-only works without them.

The deploy workflow syncs the compose file to `/opt/pms/` automatically on every
run (the `scp` step in `.github/workflows/deploy.yml`), so you don't copy it by
hand and the server always matches `main`. For a one-off manual sync before the
very first deploy, scp it from your machine:

```bash
scp docker/docker-compose.production.yml <user>@<host>:/opt/pms/
```

## File storage (Backblaze B2)

Uploads never stay on the server. PMS uses two B2 buckets with one
application key that can read and write both:

| Bucket | B2 setting | Holds |
|---|---|---|
| `B2_BUCKET` (e.g. `pms-prod`) | **Private** | receipts, maintenance photos, expense receipts, lease PDFs, feedback screenshots |
| `B2_PUBLIC_BUCKET` (e.g. `pms-prod-public`) | **Public** | logos, website banners, room and property photos |

B2 makes a whole bucket public or private and rejects uploads that ask for the
other, so the two must not be the same bucket. Private files are opened through
PMS or short-lived signed links.

### Moving a server that already has files

1. Create both buckets and one application key with access to both.
2. Add the `B2_*` lines from `docker/.env.production.example` to `/opt/pms/.env`,
   but **keep `FILESYSTEM_DISK` as it is for now**. Recreate the containers so
   they see the new settings (`docker compose --env-file .env up -d`).
3. Check, then copy (originals are never deleted; it is safe to run again):
   ```bash
   docker compose --env-file .env exec app php artisan pms:move-files-to-b2 --dry-run
   docker compose --env-file .env exec app php artisan pms:move-files-to-b2
   ```
4. Set `FILESYSTEM_DISK=b2`, recreate the containers, then run the command once
   more to catch anything uploaded in between.
5. Open a client website and a room page and check the logo and photos load.

## First deploy

1. Trigger the workflow: GitHub → Actions → "Deploy to production" → Run workflow
2. Watch the run; the SSH step prints `✅ Deployed <sha>` on success
3. Verify on the server:
   ```bash
   docker compose -f /opt/pms/docker-compose.production.yml ps
   curl -I https://pms.bjptechnologies.co.tz
   ```
4. Create the first super admin:
   ```bash
   cd /opt/pms
   docker compose -f docker-compose.production.yml --env-file .env exec app \
       php artisan tinker
   # then in tinker:
   # App\Models\SuperAdminUser::create([
   #   'name' => 'BJP Admin',
   #   'email' => 'admin@bjptechnologies.co.tz',
   #   'password' => Hash::make('change-me'),
   # ]);
   ```
5. Visit the super-admin login (`https://console.bjptechnologies.co.tz/login` once `ADMIN_DOMAIN` is set, otherwise `/admin/login`), provision the first client workspace, hand the URL to the boss.

### Super-admin console host

The super-admin panel runs on its own host so its login is not on the client site:

1. DNS (cPanel Zone Editor, duhosting.tz): an `A` record `console` → the server IP (2.31.90.61), TTL 300, like `pms`.
2. Server `.env`: `ADMIN_DOMAIN=console.bjptechnologies.co.tz`.
3. Restart the stack (`docker compose -f docker-compose.production.yml -f docker-compose.caddy.yml up -d`): Caddy gets the certificate, the panel moves to the root of that host, and `/admin` on the main site returns 404.

### Kupanga Tanzania host

House search (Kupanga Tanzania) runs on its own host; the old `/browse` links forward there:

1. DNS (cPanel Zone Editor, duhosting.tz): an `A` record `kupanga` → the server IP (2.31.90.61), TTL 300, like `console`.
2. Server `.env`: `KUPANGA_DOMAIN=kupanga.bjptechnologies.co.tz`.
3. Restart the stack and re-cache config and routes (`config:cache`, `route:cache`). House search opens at the root of that host, in Swahili first, with demo houses hidden (the Admin → Marketplace switch can still show them).

## Daily ops

**Deploy a new version:** push to `main`, then trigger the workflow.

**View live logs:**
```bash
docker compose -f /opt/pms/docker-compose.production.yml logs -f --tail=100 app
```

**Run an artisan command:**
```bash
cd /opt/pms
docker compose -f docker-compose.production.yml --env-file .env exec app \
    php artisan <cmd>
```

**Backups** — set up cron once on the host:
```bash
chmod +x /opt/pms/repo/docker/backup-postgres.sh
crontab -e
# Add:
# 30 2 * * *  /opt/pms/repo/docker/backup-postgres.sh >> /opt/pms/backups/backup.log 2>&1
```

## Dedicated host (Hetzner, with Caddy)

On a server that only runs PMS, Caddy (a container) is the edge instead of host
nginx and certbot. It listens on 80/443 and renews certificates by itself.

1. Server prep: Docker only, a `deploy` user in the `docker` group, firewall open
   on 22/80/443.
2. `sudo mkdir -p /opt/pms && sudo chown deploy:deploy /opt/pms`, then put the
   `.env` in `/opt/pms` (same `APP_KEY` as the old server) and add:
   ```
   PMS_EDGE=caddy
   ACME_EMAIL=info@bjptechnologies.co.tz
   ```
3. Point the GitHub secrets `PROD_SSH_HOST` / `PROD_SSH_USER` / `PROD_SSH_KEY` at
   the new host and run the deploy workflow. It copies
   `docker-compose.caddy.yml` and `Caddyfile` and, because of `PMS_EDGE=caddy`,
   runs both compose files.
4. Point the DNS A record at the new IP. Caddy gets the certificate on the first
   request after DNS resolves.

Manual commands on this host need both files, e.g.:
```bash
cd /opt/pms
export COMPOSE_FILE=docker-compose.production.yml:docker-compose.caddy.yml
docker compose --env-file .env ps
```

## Rollback

```bash
cd /opt/pms
./repo/docker/rollback.sh --list           # see recent SHAs
./repo/docker/rollback.sh abc1234567       # roll back

# If the SHA predates a migration, you must also rollback the schema:
docker compose -f docker-compose.production.yml --env-file .env exec app \
    php artisan migrate:rollback --step=1
```

## Memory budget on 1 GB

| Process | Approx. RSS |
|---|---|
| Existing host nginx + php-fpm + mariadb + lms site | ~300 MB |
| PMS app container (nginx + php-fpm + workers) | ~280 MB |
| Postgres container (tuned small) | ~150 MB |
| Redis container | ~20 MB |
| Scheduler container (idle) | ~50 MB |
| Kernel + buffers | ~100 MB |
| **Total** | **~900 MB** |

That leaves ~100 MB headroom on a 1 GB box. Watch swap:
```bash
free -h && docker stats --no-stream
```

If you see swap climbing or any container OOM-killed, **upgrade the box**.
Don't waste a demo trying to squeeze more out of 1 GB.

## When the demo wins

Move to a 4 GB+ host. The compose file's memory limits are conservative —
on a 4 GB box, also:
1. Add Horizon (re-enable `ShouldQueue` on notifications)
2. Add Meilisearch service
3. Bump `pm.max_children` in `docker/php-fpm.conf` to 15
4. Add the Reverb websocket service for real-time features
5. Set up Sentry (`SENTRY_DSN` env)
6. Configure Uptime Kuma external monitoring
