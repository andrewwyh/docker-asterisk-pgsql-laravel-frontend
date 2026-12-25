#!/bin/sh
set -eu

log_dir=/var/log/asterisk
marker="$log_dir/.last-monthly-rotation"

while :; do
    month=$(date -u +%Y-%m)
    previous=$(cat "$marker" 2>/dev/null || true)

    if [ "$previous" != "$month" ]; then
        for file in "$log_dir"/*.log "$log_dir"/cdr-csv/Master.csv; do
            [ -f "$file" ] || continue
            [ -s "$file" ] || continue
            cp -- "$file" "$file.$month"
            : > "$file"
        done
        printf '%s\n' "$month" > "$marker"
    fi

    sleep 86400
done
