#!/usr/bin/env bash
#
# Run the integration tests on this machine, with nothing set up beforehand.
#
# The first run downloads WordPress and creates a MySQL data folder in
# $YAML_CF_TEST_HOME (default: ~/wp-tests). Every run starts its own MySQL
# server on a spare port, runs the tests and stops the server again. A server
# that is already running on that port is used and left running.
#
# The tests wipe their database, so this never touches a real site's database.
#
# Usage:
#   composer test:integration:local
#   composer test:integration:local -- tests/Integration/GalleryFieldTest.php
#   bash bin/test-integration-local.sh --filter testSomething
#
# Settings (environment variables):
#   YAML_CF_TEST_HOME  Where WordPress and the MySQL data live (default: ~/wp-tests)
#   YAML_CF_TEST_PORT  MySQL port (default: 3399)

set -euo pipefail

BASE="${YAML_CF_TEST_HOME:-$HOME/wp-tests}"
PORT="${YAML_CF_TEST_PORT:-3399}"
WP_DIR="$BASE/wordpress"
DATA_DIR="$BASE/mysql"
SOCKET="$BASE/mysql.sock"
LOG="$BASE/mysql.log"
DB_NAME="wordpress_test"
PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

ping_db() {
  mysqladmin --protocol=TCP -h127.0.0.1 -P"$PORT" -uroot ping >/dev/null 2>&1
}

for tool in curl mysqld mysql mysqladmin php; do
  if ! command -v "$tool" >/dev/null 2>&1; then
    echo "Missing: $tool. Install it first (MySQL: brew install mysql)." >&2
    exit 1
  fi
done

mkdir -p "$BASE"

if [ ! -f "$WP_DIR/wp-settings.php" ]; then
  echo "Downloading WordPress into $WP_DIR"
  mkdir -p "$WP_DIR"
  curl -sSL https://wordpress.org/latest.tar.gz | tar -xz --strip-components=1 -C "$WP_DIR"
fi

if [ ! -d "$DATA_DIR" ]; then
  echo "Creating the MySQL data folder in $DATA_DIR"
  mysqld --initialize-insecure --datadir="$DATA_DIR" >"$LOG" 2>&1
fi

STARTED_PID=""

stop_db() {
  if [ -n "$STARTED_PID" ]; then
    mysqladmin --protocol=TCP -h127.0.0.1 -P"$PORT" -uroot shutdown >/dev/null 2>&1 || kill "$STARTED_PID" 2>/dev/null || true
    wait "$STARTED_PID" 2>/dev/null || true
  fi
}
trap stop_db EXIT

if ! ping_db; then
  echo "Starting MySQL on port $PORT"
  mysqld --datadir="$DATA_DIR" --port="$PORT" --bind-address=127.0.0.1 \
    --socket="$SOCKET" --mysqlx=OFF >>"$LOG" 2>&1 &
  STARTED_PID=$!

  for _ in $(seq 1 30); do
    ping_db && break
    if ! kill -0 "$STARTED_PID" 2>/dev/null; then
      echo "MySQL did not start. See $LOG" >&2
      STARTED_PID=""
      exit 1
    fi
    sleep 1
  done

  if ! ping_db; then
    echo "MySQL did not answer within 30 seconds. See $LOG" >&2
    exit 1
  fi
fi

mysql --protocol=TCP -h127.0.0.1 -P"$PORT" -uroot -e "CREATE DATABASE IF NOT EXISTS $DB_NAME"

cd "$PLUGIN_DIR"

set +e
WP_CORE_DIR="$WP_DIR" \
WP_TESTS_DB_NAME="$DB_NAME" \
WP_TESTS_DB_USER=root \
WP_TESTS_DB_PASSWORD='' \
WP_TESTS_DB_HOST="127.0.0.1:$PORT" \
  php -d error_reporting=8191 vendor/bin/phpunit -c phpunit-integration.xml.dist "$@"
STATUS=$?
set -e

exit $STATUS
