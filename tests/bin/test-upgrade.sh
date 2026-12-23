#!/bin/bash
# Tests the update of the module on a real HumHub in Docker: installs an old
# version from its git tag, fills it with its demo data, puts the code of
# this folder in its place, runs the migrations and checks that nothing is
# lost and that the next daily run works. Then uninstalls the module and
# installs it again: the tables must be the same as after the update.
#
# Usage, from the module root:
#   bash tests/bin/test-upgrade.sh                 # from every released version
#   bash tests/bin/test-upgrade.sh v1.1.2          # from the given versions
#
# HUMHUB_IMAGE         the HumHub to test (default humhub/humhub:1.19)
# HUMHUB_IMAGE_BEFORE  the HumHub of the old version (default: the same); with
#                      an older one HumHub is updated together with the module
#
# At most three versions are tested at the same time. Version 1.0.0 was
# never released: there is no update from it.
set -euo pipefail
export MSYS_NO_PATHCONV=1

cd "$(dirname "$0")/../.."
IMAGE="${HUMHUB_IMAGE:-humhub/humhub:1.19}"
BEFORE="${HUMHUB_IMAGE_BEFORE:-$IMAGE}"
VERSIONS=("$@")
if [ ${#VERSIONS[@]} -eq 0 ]; then
    mapfile -t VERSIONS < <(git tag --list 'v*' --sort=version:refname | grep -vx 'v1.0.0' || true)
fi
if [ ${#VERSIONS[@]} -eq 0 ]; then
    echo "No version to update from: the git tags are missing (git fetch --tags)." >&2
    exit 1
fi
WORK="$(mktemp -d)"
# Git Bash on Windows: the Windows path, which Docker can mount.
WORK="$(cd "$WORK" && (pwd -W 2> /dev/null || pwd))"

clean() {
    docker rm -f -v "$1-app" "$1-db" > /dev/null 2>&1 || true
    docker volume rm "$1-data" > /dev/null 2>&1 || true
    docker network rm "$1" > /dev/null 2>&1 || true
}

# start_app <name> <image>: HumHub without its web server, cron and queue
# worker, which would run the module in the middle of the test.
start_app() {
    docker run -d --name "$1-app" --network "$1" \
        -e HUMHUB_DOCKER__AUTOSTART_WORKER=false -e HUMHUB_DOCKER__AUTOSTART_SCHEDULER=false \
        -e HUMHUB_DOCKER__AUTOSTART_FRANKENPHP=false \
        -e HUMHUB_CONFIG__COMPONENTS__DB__DSN="mysql:host=$1-db;dbname=humhub" \
        -e HUMHUB_CONFIG__COMPONENTS__DB__USERNAME=root -e HUMHUB_CONFIG__COMPONENTS__DB__PASSWORD=root \
        -v "$1-data:/data" -v "$WORK/$1/module:/data/modules-custom/content-retention:ro" \
        -v "$WORK/$1/tools:/tools:ro" "$2" > /dev/null
    for _ in $(seq 60); do
        docker exec "$1-app" sh /tools/yii help > /dev/null 2>&1 && return
        sleep 2
    done
    docker logs "$1-app" 2>&1 | tail -20
    return 1
}

update_from() {
    set -euo pipefail
    local version="$1" name="cr-upgrade-${1//./-}"
    local dir="$WORK/$name"
    # Also when a step fails.
    trap "clean '$name'" EXIT
    clean "$name"
    yii() { docker exec "$name-app" sh /tools/yii "$@"; }

    mkdir -p "$dir/module" "$dir/tools"
    git archive --output "$dir/old.tar" "$version"
    (cd "$dir/module" && tar xf ../old.tar)
    cp "$dir/module/tests/bin/DemoDataController.php" tests/bin/UpgradeCheckController.php "$WORK/console.php" "$WORK/yii" "$dir/tools/"

    docker network create "$name" > /dev/null
    # In memory: faster, and nothing is left behind.
    docker run -d --name "$name-db" --network "$name" --tmpfs /var/lib/mysql \
        -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub mariadb:11 --innodb-flush-log-at-trx-commit=0 > /dev/null
    until docker exec "$name-db" mariadb -h127.0.0.1 --protocol=tcp -uroot -proot -e 'select 1' > /dev/null 2>&1; do sleep 2; done
    start_app "$name" "$BEFORE"
    yii installer/install-db > /dev/null
    yii installer/write-site-config HumHub admin@example.com > /dev/null
    yii installer/create-admin-account admin admin@example.com "$(head -c 18 /dev/urandom | base64)" > /dev/null
    yii module/enable content-retention > /dev/null
    yii content-retention-demo --interactive=0
    yii content-retention-upgrade/prepare

    # The new code in the same place, as an update from the Marketplace.
    find "${dir:?}/module" -mindepth 1 -delete
    tar cf - --exclude=./.git --exclude='./*.zip' --exclude=./tests . | (cd "$dir/module" && tar xf -)
    if [ "$BEFORE" != "$IMAGE" ]; then
        docker rm -f -v "$name-app" > /dev/null
        start_app "$name" "$IMAGE"
    fi
    yii migrate/up --includeModuleMigrations=1 --interactive=0 > "$dir/migrate.log" 2>&1 || { cat "$dir/migrate.log"; return 1; }
    yii cache/flush-all > /dev/null 2>&1
    # The notifications the old version left in the queue.
    yii queue/run > /dev/null
    yii content-retention/status
    yii content-retention-upgrade/check

    yii content-retention-upgrade/schema > "$dir/updated.txt"
    yii module/disable content-retention --interactive=0 > /dev/null
    if yii content-retention-upgrade/schema | grep -qv ': none$'; then
        echo "FAILED  uninstalling removes the tables"
        return 1
    fi
    echo "ok      uninstalling removes the tables"
    yii module/enable content-retention > /dev/null
    yii content-retention-upgrade/schema > "$dir/new.txt"
    if ! diff "$dir/new.txt" "$dir/updated.txt"; then
        echo "FAILED  the tables after the update (>) are those of a new installation (<)"
        return 1
    fi
    echo "ok      the tables after the update are those of a new installation"
}

cat > "$WORK/console.php" << 'PHP'
<?php
require_once '/tools/DemoDataController.php';
require_once '/tools/UpgradeCheckController.php';
return ['controllerMap' => [
    'content-retention-demo' => ['class' => 'contentRetention\dev\DemoDataController'],
    'content-retention-upgrade' => ['class' => 'contentRetention\dev\UpgradeCheckController'],
]];
PHP

# HumHub is in /opt/humhub in the image of 1.19, in /app from 1.20; the local
# configuration is in its folder "config" or in /data/config.
cat > "$WORK/yii" << 'SH'
for root in /opt/humhub /app; do
    [ -f "$root/protected/yii" ] && break
done
mkdir -p /data/config
for config in "$root/protected/config" /data/config; do
    [ ! -d "$config" ] || cp /tools/console.php "$config/console.php"
done
exec php "$root/protected/yii" "$@"
SH

echo "HumHub: $BEFORE -> $IMAGE"
failed=()
for ((i = 0; i < ${#VERSIONS[@]}; i += 3)); do
    batch=("${VERSIONS[@]:i:3}")
    pids=()
    for version in "${batch[@]}"; do
        (update_from "$version") > "$WORK/$version.log" 2>&1 &
        pids+=($!)
    done
    for j in "${!batch[@]}"; do
        status=0
        wait "${pids[j]}" || status=$?
        echo "=== ${batch[j]} -> this folder: $([ $status -eq 0 ] && echo OK || echo FAILED)"
        cat "$WORK/${batch[j]}.log"
        [ $status -eq 0 ] || failed+=("${batch[j]}")
    done
done
rm -rf "${WORK:?}"
if [ ${#failed[@]} -gt 0 ]; then
    echo "Failed: ${failed[*]}"
    exit 1
fi
echo "Every update works."
