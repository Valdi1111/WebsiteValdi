#!/bin/bash

set -eo pipefail  # Exit immediately if a command or pipeline exits with a non-zero status
umask 002

# ==========================================
# Configuration
# ==========================================
# On the server this script and its local, non-versioned configuration (website-deploy.env, see
# scripts/website-deploy.env.dist) live together in a folder owned by the deploy user, /var/www/website-valdi-deploy/.
# That folder must be writable by the deploy user: the last step replaces this script with the repository version
# (self-update), so the script itself is never edited on the server. Set DEPLOY_ENV_FILE to use another file.
SELF="$(readlink -f "${BASH_SOURCE[0]}")"
DEPLOY_ENV_FILE="${DEPLOY_ENV_FILE:-$(dirname "$SELF")/website-deploy.env}"
if [ -f "$DEPLOY_ENV_FILE" ]; then
  # shellcheck source=/dev/null
  source "$DEPLOY_ENV_FILE"
fi

APP_DIR="${APP_DIR:-/path/to/your/app}"
BACKUP_SCRIPT="${BACKUP_SCRIPT:-/path/to/your/script/mysql-backup.sh}"
NODE_SERVICES_DIR="${NODE_SERVICES_DIR:-node-services}"
SUPERVISOR_GROUP="${SUPERVISOR_GROUP:-website-valdi}"
SUPERVISOR_NODE_SERVICE="${SUPERVISOR_NODE_SERVICE:-$SUPERVISOR_GROUP:website-node-services}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.5-fpm}"
GIT_BRANCH="${GIT_BRANCH:-main}"
# Address of node-services, for the check after its restart (NODE_SERVICES_PORT of the application)
NODE_SERVICES_URL="${NODE_SERVICES_URL:-http://127.0.0.1:3003}"

# Stop before the backup and the git reset when the configuration is missing or wrong
if [ ! -e "$APP_DIR/.git" ]; then
  echo "[ERROR] APP_DIR '$APP_DIR' is not a git checkout: create $DEPLOY_ENV_FILE (see scripts/website-deploy.env.dist)." >&2
  exit 1
fi
if [ ! -x "$BACKUP_SCRIPT" ]; then
  echo "[ERROR] BACKUP_SCRIPT '$BACKUP_SCRIPT' is not an executable file: create $DEPLOY_ENV_FILE (see scripts/website-deploy.env.dist)." >&2
  exit 1
fi

echo "=============================="
echo "START DEPLOY"
echo "=============================="

cd "$APP_DIR"

echo "Load NVM"
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
nvm use default

echo "1) Backup database"
# Execute database backup script
"$BACKUP_SCRIPT"

echo "2) Stop the Messenger workers and the schedulers"
# From the pull to the cache warmup the code on disk changes piece by piece: a worker still running would mix the old
# classes it has in memory with the new ones. Not stopped here:
# - node-services, restarted further on;
# - the workers of the long jobs (type "messenger-download" in programs.list): a stop waits for the running download,
#   EPUBCheck run or copy of files, up to 30 minutes. They restart with the new code after their job
#   ("messenger:stop-workers").
LONG_JOBS="$(awk -F'|' '$1 == "messenger-download" { print ":website-messenger-" $2 }' scripts/supervisor/programs.list)"
# "status" exits with an error when a program is not running: the list matters, not the exit status
mapfile -t WORKERS < <(sudo supervisorctl status "$SUPERVISOR_GROUP:*" | awk -v group="$SUPERVISOR_GROUP:" 'index($1, group) == 1 && $1 !~ /:$/ { print $1 }' \
  | grep -vxF "$SUPERVISOR_NODE_SERVICE" | grep -vF "${LONG_JOBS:-(none)}")
if [ ${#WORKERS[@]} -eq 0 ]; then
  echo " - [WARNING] No worker found in the Supervisor group $SUPERVISOR_GROUP: nothing to stop." >&2
else
  # Not started again when the deploy fails halfway: they would run on incomplete code
  trap 'echo "[ERROR] The deploy stopped halfway and the workers are not running. Fix the problem and deploy again, or start them: sudo supervisorctl start ${WORKERS[*]}" >&2' EXIT
  # All at once: each one waits for its message (stopwaitsecs), and a single "stop" would wait for them one by one
  printf '%s\n' "${WORKERS[@]}" | xargs -P 0 -n 1 sudo supervisorctl stop || echo " - [WARNING] supervisorctl reported a failed stop." >&2
fi

echo "3) Pull latest code"
git fetch origin
git reset --hard "origin/$GIT_BRANCH"

echo "4) Purge stale Symfony cache"
# Physically remove cache before composer install to avoid ClassNotFound errors
# when bundles, namespaces, or packages have been removed or updated
rm -rf var/cache/prod var/cache/dev

echo "5) Install PHP dependencies"
composer install --no-dev --optimize-autoloader --no-interaction

echo "6) Run Doctrine migrations"
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
# The DB role hierarchy is cached in an application pool under var/share (not removed in step 4):
# clear it so role/hierarchy data migrations take effect immediately.
php bin/console cache:pool:clear core.security_hierarchy.cache --env=prod

echo "7) Warmup cache"
# Warmup production cache directly (stale cache was already cleared in step 4)
php bin/console cache:warmup --env=prod
# The pools under var/share keep what expired (the thumbnails of the file managers) until it is removed here
php bin/console cache:pool:prune --quiet --env=prod || echo " - [WARNING] The expired cache entries were not all removed." >&2

echo "8) Start the workers with the new code"
# The workers of the long jobs, still running: each one exits after its job and Supervisor starts it again
php bin/console messenger:stop-workers --env=prod
if [ ${#WORKERS[@]} -gt 0 ]; then
  sudo supervisorctl start "${WORKERS[@]}"
  trap - EXIT
fi

echo "9) Sync the chat bot commands with Discord and Telegram"
# Replaces every global slash command of the Discord application, and the command menu of the Telegram bot (private
# chats), with the commands of this version. Each is skipped with a note while its token is empty; a failure (service
# unreachable, token revoked) only warns: the site itself is deployed, and the commands can be synced again by hand
# with the same command.
php bin/console chat:commands:sync --platform=discord --env=prod || echo " - [WARNING] The Discord commands were not synced: run \"php bin/console chat:commands:sync --platform=discord --env=prod\" again." >&2
php bin/console chat:commands:sync --platform=telegram --env=prod || echo " - [WARNING] The Telegram command menu was not synced: run \"php bin/console chat:commands:sync --platform=telegram --env=prod\" again." >&2

echo "10) Install Symfony assets"
php bin/console assets:install public --no-interaction

echo "11) Install Node dependencies (frontend)"
npm ci

echo "12) Build frontend"
npm run build

echo "13) Install Node dependencies (node-services)"
cd "$NODE_SERVICES_DIR"
npm ci --omit=dev
npx playwright install chromium
cd "$APP_DIR"

echo "14) Restart node services"
# The new process must be the one answering: an old node left on the port answers /health too, so its startedAt must
# be newer than this restart. A failure here does not stop the deploy: it is reported, and the script exits with an
# error at the end.
# A failed start is retried by Supervisor, so the answer of /health decides, not the exit status of the restart.
NODE_SERVICES_FAILED=""
NODE_SERVICES_RESTARTED_AT=$(date +%s)
if ! sudo supervisorctl restart "$SUPERVISOR_NODE_SERVICE"; then
  echo " - [WARNING] supervisorctl reported a failed start of $SUPERVISOR_NODE_SERVICE: checking whether a retry succeeds." >&2
fi
NODE_SERVICES_STARTED_AT=""
for _ in $(seq 1 30); do
  NODE_SERVICES_STARTED_AT=$(curl -fsS --max-time 2 "$NODE_SERVICES_URL/health" 2>/dev/null \
    | php -r '$h = json_decode(stream_get_contents(STDIN), true); echo is_int($h["startedAt"] ?? null) ? $h["startedAt"] : "";' || true)
  if [ -n "$NODE_SERVICES_STARTED_AT" ] && [ "$NODE_SERVICES_STARTED_AT" -ge "$NODE_SERVICES_RESTARTED_AT" ]; then
    break
  fi
  sleep 1
done
if [ -z "$NODE_SERVICES_STARTED_AT" ]; then
  NODE_SERVICES_FAILED="$NODE_SERVICES_URL/health does not answer with a startedAt (no process listening, or one older than this version)"
elif [ "$NODE_SERVICES_STARTED_AT" -lt "$NODE_SERVICES_RESTARTED_AT" ]; then
  NODE_SERVICES_FAILED="$NODE_SERVICES_URL is answered by a process started before this restart (a stale node holding the port)"
else
  echo " - node-services restarted, answering on $NODE_SERVICES_URL."
fi
if [ -n "$NODE_SERVICES_FAILED" ]; then
  echo " - [ERROR] node-services: $NODE_SERVICES_FAILED. The deploy goes on and fails at the end." >&2
fi

echo "15) Point the Telegram bot to its webhook"
# After the workers started again: the updates are handled by the core worker, which must run this version.
# Sends the Telegram updates (chat commands, buttons) to ${DEFAULT_URI}/webhook/telegram with TELEGRAM_WEBHOOK_SECRET.
# Skipped with a note while TELEGRAM_DSN has no bot token or the secret is empty; a failure (Telegram unreachable, URL
# refused) only warns: the site itself is deployed, and the webhook can be set again by hand with the same command.
php bin/console telegram:webhook:set --env=prod || echo " - [WARNING] The Telegram webhook was not set: run \"php bin/console telegram:webhook:set --env=prod\" again (\"telegram:webhook:info\" shows its state)." >&2

#echo "16) Reset OPcache & PHP-FPM"
# Reload PHP-FPM to flush OPcache without dropping in-flight HTTP requests
#sudo systemctl reload "$PHP_FPM_SERVICE"

echo "17) Update the deploy script"
# Replace this script with the version just pulled, so changes to it are deployed too.
# The new file is written next to it and moved over it: mv swaps the directory entry to a new inode, while the
# running bash keeps reading the old file it has open. This run therefore finishes with the old code, and the
# new version applies from the next deploy. (Writing over the file in place would change it under the running bash.)
REPO_DEPLOY_SCRIPT="$APP_DIR/scripts/website-deploy.sh"
if [ "$SELF" = "$(readlink -f "$REPO_DEPLOY_SCRIPT")" ]; then
  echo " - Running from the repository copy: nothing to update."
elif install -m 0755 "$REPO_DEPLOY_SCRIPT" "$SELF.new" && mv "$SELF.new" "$SELF"; then
  echo " - $SELF updated (effective from the next deploy)."
else
  # The application is already deployed: report the problem without failing the whole deploy
  rm -f "$SELF.new"
  echo " - [WARNING] Could not update $SELF: its folder $(dirname "$SELF") must be writable by $(id -un) (e.g. /var/www/website-valdi-deploy/ owned by the deploy user). Copy $REPO_DEPLOY_SCRIPT there manually." >&2
fi

if [ -n "$NODE_SERVICES_FAILED" ]; then
  echo "==============================" >&2
  echo "DEPLOY COMPLETED, BUT node-services IS NOT RUNNING THIS VERSION" >&2
  echo "==============================" >&2
  echo "$NODE_SERVICES_FAILED. To fix it (docs/SERVER_SETUP_AND_DEPLOY.md, §2.7, \"node-services holding the port with an old process\"):" >&2
  echo "  sudo supervisorctl stop $SUPERVISOR_NODE_SERVICE" >&2
  echo "  sudo ss -ltnp 'sport = :${NODE_SERVICES_URL##*:}'   # must list nothing: otherwise kill the PID shown" >&2
  echo "  sudo supervisorctl start $SUPERVISOR_NODE_SERVICE" >&2
  exit 1
fi

echo "=============================="
echo "DEPLOY COMPLETED"
echo "=============================="
