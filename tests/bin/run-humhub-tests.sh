#!/bin/bash
# Runs the HumHub-bound tests (unit and functional) in Docker, with the
# official HumHub 1.19 image (which ships Codeception and the core test
# suite) and a MariaDB container for the humhub_test database.
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-tests.sh [unit|functional] [--keep]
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
DB="${CR_TEST_NAME:-cr-test}-db"
APP="${CR_TEST_NAME:-cr-test}-humhub"
IMAGE="${HUMHUB_IMAGE:-humhub/humhub:1.19}"

if ! docker inspect "$DB" > /dev/null 2>&1; then
    docker run -d --name "$DB" -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test mariadb:11 \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci > /dev/null
    # The test configuration of HumHub connects to 127.0.0.1: the app
    # container shares the network of the database container.
    MSYS_NO_PATHCONV=1 docker run -d --name "$APP" --network "container:$DB" \
        -e HUMHUB_PATH=/opt/humhub \
        -v "$MODULE_DIR:/opt/humhub/protected/modules/content-retention" \
        --entrypoint sleep "$IMAGE" infinity > /dev/null
    # Over TCP: while it initialises, the server answers only on its socket.
    until docker exec "$DB" mariadb -h127.0.0.1 --protocol=tcp -uroot -proot -e 'select 1' > /dev/null 2>&1; do sleep 2; done
    # The image entrypoint, replaced here, would initialise /data.
    docker exec "$APP" sh -c '
        set -e
        mkdir -p /data/themes /data/assets /data/uploads /opt/humhub/assets/tests /opt/humhub/uploads/tests
        cd /opt/humhub
        php protected/humhub/tests/codeception/bin/yii migrate/up --includeModuleMigrations=1 --interactive=0 > /dev/null
        php protected/humhub/tests/codeception/bin/yii installer/auto > /dev/null
        # Runs the module migrations and marks it enabled for every suite.
        php protected/humhub/tests/codeception/bin/yii module/enable content-retention > /dev/null
        cd protected/humhub/tests && php ../../vendor/bin/codecept build > /dev/null'
    # Minimal tables of modules that are not part of the core (Report
    # Content, Gallery, Mail, Custom Pages), with only the columns the checks read, so that the
    # checks that read them are tested too. Table and column names are those
    # of the migrations of the modules.
    docker exec "$DB" mariadb -uroot -proot humhub_test -e '
        CREATE TABLE IF NOT EXISTS report_content (id INT AUTO_INCREMENT PRIMARY KEY, content_id INT NOT NULL);
        CREATE TABLE IF NOT EXISTS gallery_gallery (id INT AUTO_INCREMENT PRIMARY KEY, thumb_file_id INT NULL);
        CREATE TABLE IF NOT EXISTS message_entry (id INT AUTO_INCREMENT PRIMARY KEY, content TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS custom_pages_template_element_content (id INT AUTO_INCREMENT PRIMARY KEY, dyn_attributes TEXT NULL);'
fi

docker exec "$APP" sh -c "cd /opt/humhub/protected/modules/content-retention/tests \
    && php /opt/humhub/protected/vendor/bin/codecept build > /dev/null \
    && php -d 'error_reporting=E_ALL & ~E_DEPRECATED' /opt/humhub/protected/vendor/bin/codecept run $SUITE ${CR_TEST_FILE:-}" || status=$?

if [ "$KEEP" != "--keep" ]; then
    # -v: with their anonymous volumes.
    docker rm -f -v "$APP" "$DB" > /dev/null
fi
exit "${status:-0}"
