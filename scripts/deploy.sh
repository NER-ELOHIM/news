#!/usr/bin/env bash
# Ships the code to the server, rebuilds the image and installs the weekly cron.
# Usage: ISSACAR_DEPLOY_HOST=user@host scripts/deploy.sh
# The server keeps only news.env (mode 600) and data/ (the edition archive).
set -euo pipefail
host="${ISSACAR_DEPLOY_HOST:?set ISSACAR_DEPLOY_HOST=user@host}"
dir="${ISSACAR_DEPLOY_DIR:-issacar}"
# Sundays 12:00 UTC = 09:00 in Brasília. One line, replaced on every deploy.
cron="0 12 * * 0 cd ~/$dir && docker compose run --rm issacar >> ~/$dir/weekly.log 2>&1"
cd "$(dirname "$0")/.."
ssh "$host" "mkdir -p $dir/data"
rsync -a --delete-after Dockerfile .dockerignore compose.yaml bin src "$host:$dir/"
ssh "$host" "cd $dir && test -f news.env && docker compose --profile job build --quiet \
  && (crontab -l 2>/dev/null | grep -v 'docker compose run --rm issacar'; echo '$cron') | crontab -"
echo "deployed to $host:$dir; cron: $cron"
