#!/bin/sh
set -e

# Production Condition 1 & 3: Railway Persistent Volume Safeguard
# If running in Railway production (RAILWAY_ENVIRONMENT or RAILWAY_PROJECT_ID set),
# ensure /data is mounted and writable. Never fall back to container disk in production.
VOLUME_DIR="${RAILWAY_VOLUME_MOUNT_PATH:-}"
if [ -z "$VOLUME_DIR" ] && [ -d "/data" ]; then
    VOLUME_DIR="/data"
fi

if [ -n "$RAILWAY_ENVIRONMENT" ] || [ -n "$RAILWAY_PROJECT_ID" ]; then
    if [ -z "$VOLUME_DIR" ] || [ ! -d "$VOLUME_DIR" ] || [ ! -w "$VOLUME_DIR" ]; then
        echo "[CRITICAL ERROR] Production Railway persistent volume is NOT mounted or NOT writable at /data!" >&2
        echo "[CRITICAL ERROR] Refusing to start on ephemeral container disk to prevent data loss." >&2
        echo "[CRITICAL ERROR] Please attach a persistent volume mounted to /data in Railway service settings." >&2
        exit 1
    fi
fi

if [ -n "$VOLUME_DIR" ] && [ -d "$VOLUME_DIR" ]; then
    # The portal's database is portal.sqlite on this volume. Turso is no longer used for the live data:
    # the Turso variables are switched off here so the portal can never read or write Turso by mistake.
    # TURSO_IMPORT copies Turso onto the volume ONLY when the volume has no database with students yet
    # (an existing database is never replaced; that is how students went missing when a new volume was attached
    # and Turso's old copy was put on it). TURSO_IMPORT_FORCE=yes overrides this, keeping the old file.
    if [ -n "$TURSO_IMPORT" ]; then
        HAS_STUDENTS="$(php -r '$f=$argv[1]; if(!is_file($f)){echo 0;exit;} try{$p=new PDO("sqlite:".$f);echo (int)$p->query("SELECT COUNT(*) FROM students")->fetchColumn();}catch(Throwable $e){echo 0;}' "$VOLUME_DIR/portal.sqlite" 2>/dev/null || echo 0)"
        if [ "${HAS_STUDENTS:-0}" -gt 0 ] && [ "$TURSO_IMPORT_FORCE" != "yes" ]; then
            echo "[Railway Init] TURSO_IMPORT is set but $VOLUME_DIR/portal.sqlite already has $HAS_STUDENTS students: NOT copying from Turso."
            echo "[Railway Init] You can delete TURSO_IMPORT, TURSO_DATABASE_URL and TURSO_AUTH_TOKEN from Railway -> Variables."
        elif [ -z "$TURSO_DATABASE_URL" ] || [ -z "$TURSO_AUTH_TOKEN" ]; then
            echo "[Railway Init] TURSO_IMPORT is set but TURSO_DATABASE_URL / TURSO_AUTH_TOKEN are missing: nothing copied."
        elif [ "$(cat "$VOLUME_DIR/.turso_imported" 2>/dev/null)" != "$TURSO_IMPORT" ] || [ "$TURSO_IMPORT_FORCE" = "yes" ]; then
            echo "[Railway Init] Copying the data from Turso to $VOLUME_DIR/portal.sqlite (TURSO_IMPORT=$TURSO_IMPORT)..."
            if ! php /app/portal/app/turso_import.php "$VOLUME_DIR/portal.sqlite"; then
                echo "[CRITICAL ERROR] Copy from Turso failed; not starting so no one works on old data." >&2
                exit 1
            fi
            printf '%s' "$TURSO_IMPORT" > "$VOLUME_DIR/.turso_imported"
        fi
    fi
    # From here on the portal uses only the database on the volume.
    unset TURSO_DATABASE_URL TURSO_AUTH_TOKEN
    if [ ! -f "$VOLUME_DIR/portal.sqlite" ]; then
        echo "[Railway Init] First boot with persistent volume: copying existing portal.sqlite to $VOLUME_DIR/portal.sqlite..."
        cp /app/portal/app/portal.sqlite "$VOLUME_DIR/portal.sqlite"
    fi
    export PORTAL_SQLITE="$VOLUME_DIR/portal.sqlite"
    echo "[Railway Init] Using persistent volume database at $PORTAL_SQLITE..."
else
    export PORTAL_SQLITE="/app/portal/app/portal.sqlite"
    echo "[Local/Preview Init] Using local database at $PORTAL_SQLITE..."
fi

chmod 664 "$PORTAL_SQLITE" 2>/dev/null || true
chmod 775 "$(dirname "$PORTAL_SQLITE")" 2>/dev/null || true
mkdir -p /app/portal/uploads/cache /app/portal/uploads/documents

# Keep uploaded student documents and meeting recordings on the persistent volume.
# Without this they live on container disk and are wiped on every redeploy/restart.
if [ -n "$VOLUME_DIR" ] && [ -d "$VOLUME_DIR" ] && [ -w "$VOLUME_DIR" ]; then
    mkdir -p "$VOLUME_DIR/uploads"
    if [ ! -L /app/portal/uploads ]; then
        cp -an /app/portal/uploads/. "$VOLUME_DIR/uploads/" 2>/dev/null || true
        rm -rf /app/portal/uploads
        ln -s "$VOLUME_DIR/uploads" /app/portal/uploads
    fi
    mkdir -p "$VOLUME_DIR/uploads/cache" "$VOLUME_DIR/uploads/documents" "$VOLUME_DIR/uploads/meetings"
    echo "[Railway Init] Uploads stored on persistent volume at $VOLUME_DIR/uploads"
fi

# Postgres (Railway's Postgres service, DATABASE_URL): the first start copies every table from portal.sqlite into
# Postgres; later starts see the copy and do nothing. The SQLite file stays on the volume as a backup.
# PORTAL_DB=sqlite in Variables switches back to the SQLite file.
case "$DATABASE_URL" in
    postgres://*|postgresql://*)
        if [ "$PORTAL_DB" != "sqlite" ]; then
            echo "[Postgres] DATABASE_URL is set: the portal keeps its data in Postgres."
            if ! php /app/portal/app/pg_setup.php "$PORTAL_SQLITE"; then
                echo "[CRITICAL ERROR] Could not prepare Postgres (see the line above). Not starting, so nothing is saved in the wrong place." >&2
                exit 1
            fi
        fi
        ;;
esac

# Automatically apply any pending database migrations (001..006) idempotently on startup
echo "[Railway Init] Running pending database migrations..."
php /app/portal/app/migrate.php || true

# Background cron runner for reminders (runs hourly via CLI)
(
    while true; do
        sleep 3600
        echo "[Cron] Running reminders check..."
        php /app/portal/cron/reminders.php || true
    done
) &
CRON_PID=$!

# OCR worker: every 5 minutes reads a few new / changed documents (Admin -> OCR)
(
    sleep 60
    while true; do
        php /app/portal/cron/ocr.php || true
        sleep 300
    done
) &
OCR_PID=$!

# Admissions Reader worker: every 2 minutes starts the scheduled run when due and reads a few programmes' pages
(
    sleep 90
    while true; do
        php /app/portal/cron/reader.php || true
        sleep 120
    done
) &
READER_PID=$!

trap "kill $CRON_PID $OCR_PID $READER_PID 2>/dev/null || true" EXIT INT TERM

PORT_NUM="${PORT:-8000}"
echo "[Railway Start] Starting Processing Team Portal on 0.0.0.0:${PORT_NUM}..."
# Several workers so one slow request (backup, AI reply, big upload) does not block other staff
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-8}"
exec php -d upload_max_filesize=25M -d post_max_size=30M -S "0.0.0.0:${PORT_NUM}" -t /app/portal /app/portal/router.php
