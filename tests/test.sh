#!/usr/bin/env bash

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PACKAGE_ROOT="$(dirname "$SCRIPT_DIR")"

echo "[*] Package root detected at: $PACKAGE_ROOT"

TEMP_DIR=$(mktemp -d -t tarantool_ephemeral_XXXXXX)
echo "[*] Created ephemeral sandbox at: $TEMP_DIR"

cleanup() {
    echo "[*] Stopping ephemeral Tarantool instance and cleaning up..."
    if [ ! -z "$TARANTOOL_PID" ]; then
        kill "$TARANTOOL_PID" > /dev/null 2>&1 || true
    fi
    rm -rf "$TEMP_DIR"
    echo "[*] Sandbox destroyed. Clean slate restored."
}
trap cleanup EXIT

cd "$TEMP_DIR"

echo "[*] Booting isolated ephemeral Tarantool instance on port 3311..."
tarantool -e "
box.cfg{
    listen = 3311,
    work_dir = '$TEMP_DIR',
    vinyl_dir = '$TEMP_DIR',
    memtx_dir = '$TEMP_DIR',
    wal_dir = '$TEMP_DIR',
    background = false,
    memtx_use_mvcc_engine = true
}
if not box.schema.user.exists('testuser') then
    box.schema.user.create('testuser', {password = 'testpassword'})
end
box.schema.user.grant('testuser', 'super', nil, nil, {if_not_exists = true})
" > "$TEMP_DIR/tarantool.log" 2>&1 &

TARANTOOL_PID=$!
sleep 2

export DB_CONNECTION=tarantool
export DB_HOST=127.0.0.1
export DB_PORT=3311
export DB_USERNAME=testuser
export DB_PASSWORD=testpassword
export DB_DATABASE=app
export TARANTOOL_HOST=127.0.0.1
export TARANTOOL_PORT=3311
export TARANTOOL_USERNAME=testuser
export TARANTOOL_PASSWORD=testpassword
export TARANTOOL_DATABASE=app
export DB_CONNECTION_LEVEL="${DB_CONNECTION_LEVEL:-basic}"

echo "[*] Initializing temporary Composer project..."
composer init --no-interaction --stability=dev --name="test/tarantool-ephemeral" > /dev/null 2>&1
composer config allow-plugins true > /dev/null 2>&1
composer config repositories.local '{"type": "path", "url": "'"$PACKAGE_ROOT"'", "options": {"symlink": false}}'

echo "[*] Installing required packages..."
composer require --dev --no-interaction illuminate/database "pestphp/pest:^2.0|^3.0" "local/laravel-tarantool-nosql:*"

echo "[*] Creating phpunit.xml..."
cat << 'EOF' > phpunit.xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit colors="true">
    <testsuites>
        <testsuite name="Ephemeral Test Suite">
            <directory>tests</directory>
        </testsuite>
    </testsuites>
    <php>
        <env name="DB_CONNECTION" value="tarantool" force="true" />
        <env name="DB_HOST" value="127.0.0.1" force="true" />
        <env name="DB_PORT" value="3311" force="true" />
        <env name="DB_USERNAME" value="testuser" force="true" />
        <env name="DB_PASSWORD" value="testpassword" force="true" />
        <env name="DB_DATABASE" value="app" force="true" />
    </php>
</phpunit>
EOF

echo "[*] Copying package tests into sandbox..."
cp -r "$SCRIPT_DIR" "$TEMP_DIR/tests"

echo "[*] Executing Pest test suite..."
vendor/bin/pest