#!/bin/bash
# Runs the HumHub-bound tests (unit and functional) in Docker, with the
# official HumHub 1.19 image (which ships Codeception and the core test
# suite) and a database container for the humhub_test database: MariaDB 11
# by default, MySQL 8.4 with DB_ENGINE=mysql — HumHub supports both, and
# they differ (information_schema statistics, reserved words).
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-tests.sh [unit|functional] [--keep]
#   HUMHUB_IMAGE=humhub/humhub:1.20.0 bash tests/bin/run-humhub-tests.sh   # another version
#   CR_TEST_FILE=HumHubContractTest bash tests/bin/run-humhub-tests.sh unit  # one file
#   DB_ENGINE=mysql bash tests/bin/run-humhub-tests.sh unit
#
# tests/bin/run-humhub-matrix.sh runs every supported version, both engines
# and the upgrade tests.
#
# --keep leaves the two containers running for faster later runs; they are
# reused when they exist.
set -euo pipefail

SUITE="${1:-}"
KEEP="${2:-}"
[ "$SUITE" = "--keep" ] && { KEEP="--keep"; SUITE=""; }
# Git Bash on Windows: the Windows path, which Docker can mount (-W).
MODULE_DIR="$(cd "$(dirname "$0")/../.." && (pwd -W 2> /dev/null || pwd))"
# CR_TEST_NAME: other container names, to run parts of the suite at the same
# time, each from its own copy of the module directory.
# The names carry the id of the module: the sibling modules of the author run
# the same kind of containers, and must never take these.
ENGINE="${DB_ENGINE:-mariadb}"
DB="${CR_TEST_NAME:-content-retention-test}-db-$ENGINE"
APP="${CR_TEST_NAME:-content-retention-test}-humhub-$ENGINE"
IMAGE="${HUMHUB_IMAGE:-humhub/humhub:1.19}"
if [ "$ENGINE" = "mysql" ]; then
    DB_IMAGE=mysql:8.4 DB_CLI=mysql
    DB_ENV="-e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=humhub_test"
    DB_TUNING="--innodb-flush-log-at-trx-commit=0"
else
    DB_IMAGE=mariadb:11 DB_CLI=mariadb
    DB_ENV="-e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test"
    DB_TUNING="--innodb-flush-log-at-trx-commit=0"
fi

# Where HumHub is in the image: /opt/humhub in 1.19, /app from 1.20.
HUMHUB="$(MSYS_NO_PATHCONV=1 docker run --rm --entrypoint sh "$IMAGE" -c \
    'for d in /opt/humhub /app; do if [ -d "$d/protected/humhub/tests" ]; then echo "$d"; break; fi; done')"
if [ -z "$HUMHUB" ]; then
    echo "$IMAGE has no HumHub with its test suite in a known folder." >&2
    exit 1
fi

# Containers left by another run are reused only when they run the version
# of HumHub asked for, serve this folder and their install is complete: a
# run stopped during the setup leaves a half installed database whose tests
# all fail on missing tables.
installed() {
    [ "$(docker inspect -f '{{.Config.Image}}' "$APP" 2>/dev/null)" = "$IMAGE" ] \
        && docker exec "$APP" sh -c "test -f $HUMHUB/protected/modules/content-retention/tests/bin/run-humhub-tests.sh" > /dev/null 2>&1 \
        && [ "$(docker exec "$DB" "$DB_CLI" -h127.0.0.1 -uroot -proot humhub_test -N -e "SELECT
            (SELECT COUNT(*) FROM module_enabled WHERE module_id='content-retention')
            + 0 * (SELECT COUNT(*) FROM live) + 0 * (SELECT COUNT(*) FROM report_content)" 2>/dev/null)" = 1 ]
}
if docker inspect "$DB" > /dev/null 2>&1 && ! installed; then
    echo "Containers $DB/$APP are incomplete or run another HumHub: recreating them." >&2
    docker rm -f -v "$APP" "$DB" > /dev/null 2>&1 || true
fi

if ! docker inspect "$DB" > /dev/null 2>&1; then
    # A setup that fails leaves nothing behind to be reused.
    trap 'docker rm -f -v "$APP" "$DB" > /dev/null 2>&1 || true' ERR
    # In memory: faster, and nothing is left behind.
    # shellcheck disable=SC2086
    MSYS_NO_PATHCONV=1 docker run -d --name "$DB" --tmpfs /var/lib/mysql $DB_ENV "$DB_IMAGE" \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci $DB_TUNING > /dev/null
    # The test configuration of HumHub connects to 127.0.0.1: the app
    # container shares the network of the database container.
    MSYS_NO_PATHCONV=1 docker run -d --name "$APP" --network "container:$DB" \
        -e HUMHUB_PATH="$HUMHUB" \
        -v "$MODULE_DIR:$HUMHUB/protected/modules/content-retention" \
        --entrypoint sleep "$IMAGE" infinity > /dev/null
    # Over TCP: while it initialises, the server answers only on its socket.
    until docker exec "$DB" "$DB_CLI" -h127.0.0.1 --protocol=tcp -uroot -proot -e 'select 1' > /dev/null 2>&1; do sleep 2; done
    # The image entrypoint, replaced here, would initialise /data.
    docker exec "$APP" sh -c '
        set -e
        mkdir -p /data/themes /data/assets /data/uploads "$HUMHUB_PATH/assets/tests" "$HUMHUB_PATH/uploads/tests"
        cd "$HUMHUB_PATH"
        php protected/humhub/tests/codeception/bin/yii migrate/up --includeModuleMigrations=1 --interactive=0 > /dev/null
        php protected/humhub/tests/codeception/bin/yii installer/auto > /dev/null
        # Runs the module migrations and marks it enabled for every suite.
        php protected/humhub/tests/codeception/bin/yii module/enable content-retention > /dev/null
        cd protected/humhub/tests && php ../../vendor/bin/codecept build > /dev/null'
    # Minimal tables of modules that are not part of the core (Report
    # Content, Gallery, Mail, Custom Pages), with only the columns the checks read, so that the
    # checks that read them are tested too. Table and column names are those
    # of the migrations of the modules.
    docker exec "$DB" "$DB_CLI" -uroot -proot humhub_test -e '
        CREATE TABLE IF NOT EXISTS report_content (id INT AUTO_INCREMENT PRIMARY KEY, content_id INT NOT NULL);
        CREATE TABLE IF NOT EXISTS gallery_gallery (id INT AUTO_INCREMENT PRIMARY KEY, thumb_file_id INT NULL);
        CREATE TABLE IF NOT EXISTS message_entry (id INT AUTO_INCREMENT PRIMARY KEY, content TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS custom_pages_template_element_content (id INT AUTO_INCREMENT PRIMARY KEY, dyn_attributes TEXT NULL);'
    installed || { echo "The setup of the test containers is incomplete." >&2; false; }
    trap - ERR
fi

docker exec "$APP" sh -c "cd $HUMHUB/protected/modules/content-retention/tests \
    && php $HUMHUB/protected/vendor/bin/codecept build > /dev/null \
    && php -d 'error_reporting=E_ALL & ~E_DEPRECATED' $HUMHUB/protected/vendor/bin/codecept run $SUITE ${CR_TEST_FILE:-}" || status=$?

if [ "$KEEP" != "--keep" ]; then
    # -v: with their anonymous volumes.
    docker rm -f -v "$APP" "$DB" > /dev/null
fi
exit "${status:-0}"
