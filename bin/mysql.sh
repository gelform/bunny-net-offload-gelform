#!/bin/sh
# A local MySQL 8.4 for the PHPUnit suite, as a plain background process: no LocalWP, no brew, no containers.
#
#   bin/mysql.sh start    # first run initialises the data folder and creates the test database
#   bin/mysql.sh stop
#   bin/mysql.sh status
#
# The server is Oracle's official macOS archive, unpacked once and shared by every project:
#   ~/opt/mysql-8.4 -> ~/opt/mysql-8.4.x-macos15-arm64
# Each project runs its own instance. This one's data lives outside the repo (not in OneDrive):
# ~/opt/mysql-data/bnog. Socket /tmp/mysql-bnog.sock, TCP 127.0.0.1:3322. User root, password root.
#
# Database: wordpress_test, which the WordPress test suite empties and refills on every run.
set -eu

BASE="${MYSQL_BASE:-$HOME/opt/mysql-8.4}"
DATA="${MYSQL_DATA:-$HOME/opt/mysql-data/bnog}"
SOCK=/tmp/mysql-bnog.sock
PORT=3322
DATABASES="wordpress_test"

# ping succeeds whenever the server answers, even before root has its password.
running() { [ -S "$SOCK" ] && "$BASE/bin/mysqladmin" --socket="$SOCK" -uroot ping >/dev/null 2>&1; }

case "${1:-}" in
start)
    [ -x "$BASE/bin/mysqld" ] || { echo "No MySQL at $BASE: unpack Oracle's macOS archive into ~/opt and symlink it there." >&2; exit 1; }
    if running; then
        already=1
    else
        already=0
        if [ ! -d "$DATA/mysql" ]; then
            mkdir -p "$DATA"
            "$BASE/bin/mysqld" --no-defaults --initialize-insecure --basedir="$BASE" --datadir="$DATA" >/dev/null 2>&1
        fi
        # Own session (perl's setsid; macOS has no setsid command), so a Ctrl-C in the
        # terminal that started it doesn't reach it.
        perl -MPOSIX -e 'POSIX::setsid(); exec @ARGV or die "exec: $!"' -- \
            "$BASE/bin/mysqld" --no-defaults --basedir="$BASE" --datadir="$DATA" --socket="$SOCK" --port="$PORT" \
            --bind-address=127.0.0.1 --mysqlx=OFF --pid-file="$DATA/mysqld.pid" --log-error="$DATA/mysqld.err" \
            --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null 2>&1 &
        i=0
        until running; do
            i=$((i + 1)); [ "$i" -gt 60 ] && { echo "MySQL didn't start; see $DATA/mysqld.err" >&2; exit 1; }
            sleep 0.5
        done
    fi
    # Root still passwordless means first-run setup never finished: decided by asking the server.
    if "$BASE/bin/mysql" --socket="$SOCK" -uroot -e 'SELECT 1' >/dev/null 2>&1; then
        "$BASE/bin/mysql" --socket="$SOCK" -uroot -e "ALTER USER 'root'@'localhost' IDENTIFIED BY 'root'; CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY 'root'; GRANT ALL ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;"
    fi
    for db in $DATABASES; do
        MYSQL_PWD=root "$BASE/bin/mysql" --socket="$SOCK" -uroot -e "CREATE DATABASE IF NOT EXISTS \`$db\`" ||
            { echo "Couldn't create $db as root/root; see $DATA/mysqld.err" >&2; exit 1; }
    done
    if [ "$already" = 1 ]; then echo "MySQL already running ($SOCK)."
    else echo "MySQL running: socket $SOCK, 127.0.0.1:$PORT, databases: $DATABASES"; fi
    ;;
stop)
    if running; then
        # root/root normally; passwordless if a first start never finished setup.
        if MYSQL_PWD=root "$BASE/bin/mysqladmin" --socket="$SOCK" -uroot shutdown 2>/dev/null ||
            "$BASE/bin/mysqladmin" --socket="$SOCK" -uroot shutdown 2>/dev/null; then
            echo "MySQL stopped."
        else
            echo "Couldn't shut down MySQL as root; see $DATA/mysqld.err" >&2; exit 1
        fi
    else echo "MySQL not running."; fi
    ;;
status)
    if running; then echo "MySQL running ($SOCK, 127.0.0.1:$PORT)."; else echo "MySQL not running."; exit 1; fi
    ;;
*)
    echo "Usage: $0 start|stop|status" >&2; exit 2
    ;;
esac
