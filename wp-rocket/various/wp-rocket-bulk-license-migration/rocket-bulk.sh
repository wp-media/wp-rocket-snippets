#!/usr/bin/env bash
# Keep this wrapper beside the private rocket-license-migrate.php file.
# Check discovers WP Rocket installs and publishes wp-rocket-installed.txt.
set -euo pipefail
umask 077

fail() {
    printf '%s\n' "$*" >&2
    exit 1
}

mode=${1:-}
if [[ $# -ne 1 || ( $mode != check && $mode != apply && $mode != list ) ]]; then
    fail "Usage: $0 check|apply|list"
fi

base_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)

if [[ $mode == list ]]; then
    for report_mode in check apply; do
        report="$base_dir/latest-$report_mode/results.jsonl"
        printf '%s\n' "latest-$report_mode/results.jsonl"
        if [[ ! -e $report ]]; then
            printf 'No report yet.\n'
        elif [[ ! -r $report ]]; then
            printf 'Report is unreadable.\n'
        elif [[ ! -s $report ]]; then
            printf 'Report is empty.\n'
        else
            cat -- "$report"
        fi
    done
    exit 0
fi

migration_script="$base_dir/rocket-license-migrate.php"
inventory="$base_dir/wp-rocket-installed.txt"
sites_root=${ROCKET_SITE_ROOT:-/home}
ftp_user=wphan3418

command -v wp >/dev/null || fail "WP-CLI is required."
command -v php >/dev/null || fail "PHP CLI is required."
[[ -r $migration_script ]] || fail "Cannot read $migration_script"
ftp_group=$(id -gn "$ftp_user") || fail "Cannot find the primary group for $ftp_user."

# WordPress is launched only for an installation path with a core loader.
# Record the installation path alongside the site's URL so apply can identify it.
run_site() {
    local site_path=$1 run_mode=$2 output=$3 raw exit_code=0

    site_result=''
    if [[ $site_path != /* || ! -f $site_path/wp-load.php ]]; then
        printf 'Invalid WordPress path: %s\n' "$site_path" >>"$report_dir/errors.log"
        return 1
    fi

    raw=$(ROCKET_MIGRATION_BACKUP_DIR="$report_dir" \
        wp --allow-root --path="$site_path" eval-file "$migration_script" "$run_mode" \
        </dev/null 2>>"$report_dir/errors.log") || exit_code=$?

    if ! site_result=$(php -r '
        $row = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($row) || ($row["mode"] ?? null) !== $argv[2]
            || !is_string($row["site"] ?? null) || !is_string($row["status"] ?? null)) {
            exit(1);
        }
        $row["site_path"] = $argv[1];
        echo json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    ' "$site_path" "$run_mode" <<<"$raw" 2>>"$report_dir/errors.log"); then
        printf 'No migration result for %s (WP-CLI exit %s)\n' "$site_path" "$exit_code" >>"$report_dir/errors.log"
        return 1
    fi

    printf '%s\n' "$site_result" >>"$output"
    return "$exit_code"
}

publish_report() {
    # Share result files with the FTP group while keeping settings backups private.
    chgrp -- "$ftp_group" "$report_dir"
    find "$report_dir" -type f ! -name 'wp-rocket-settings-*' \
        -exec chgrp -- "$ftp_group" {} + -exec chmod 0640 {} +
    chmod 0750 "$report_dir"

    # A relative link stays inside the FTP directory tree. Rename it atomically.
    ln -s -- "${report_dir##*/}" "$report_dir/.latest"
    php -r 'exit(rename($argv[1], $argv[2]) ? 0 : 1);' \
        "$report_dir/.latest" "$base_dir/latest-$mode"
    if [[ $mode == check && $(readlink "$inventory" || true) != latest-check/sites-checked.txt ]]; then
        ln -s -- latest-check/sites-checked.txt "$report_dir/.inventory"
        php -r 'exit(rename($argv[1], $argv[2]) ? 0 : 1);' "$report_dir/.inventory" "$inventory"
    fi
    printf 'Latest report: %s/latest-%s/results.jsonl\n' "$base_dir" "$mode"
    printf 'Archived report: %s/results.jsonl\n' "$report_dir"
}

if [[ $mode == check ]]; then
    [[ $sites_root == /* && -d $sites_root && -r $sites_root ]] || fail "Cannot scan $sites_root"
else
    command -v flock >/dev/null || fail "flock is required for apply."
    exec 9>>"$base_dir/.rocket-bulk-apply.lock"
    flock -n 9 || fail "Another apply run is in progress."

    # Resolve latest-check once. Later check runs may publish a different link.
    check_name=$(readlink "$base_dir/latest-check") || fail "Run $0 check first."
    [[ $check_name == wp-rocket-check.* && $check_name != */* ]] || fail "Invalid latest-check link."
    check_dir="$base_dir/$check_name"
    [[ ! -L $check_dir && -r $check_dir/results.jsonl ]] || fail "Cannot read the archived check report."
fi

timestamp=$(date -u +%Y%m%dT%H%M%SZ)
report_dir=$(mktemp -d "$base_dir/wp-rocket-$mode.$timestamp.XXXXXX")
: >"$report_dir/results.jsonl"
: >"$report_dir/errors.log"
: >"$report_dir/failed-sites.txt"

if [[ $mode == check ]]; then
    if [[ -f $inventory && ! -L $inventory ]]; then
        cp -- "$inventory" "$report_dir/previous-inventory.txt"
    fi
    # Detect the standard layout from files, even when a site cannot load PHP.
    for site_path in "$sites_root"/*/public_html; do
        [[ -f $site_path/wp-load.php && -f $site_path/wp-content/plugins/wp-rocket/wp-rocket.php ]] || continue
        printf '%s\n' "$site_path"
    done >"$report_dir/sites-checked.txt"
    printf 'WP Rocket inventory: %s\n' "$inventory"
    while IFS= read -r site_path; do
        if ! run_site "$site_path" check-only "$report_dir/results.jsonl"; then
            printf '%s\n' "$site_path" >>"$report_dir/failed-sites.txt"
        fi
    done <"$report_dir/sites-checked.txt"
else
    printf '%s\n' "$check_dir/results.jsonl" >"$report_dir/source-check.txt"
    : >"$report_dir/recheck.jsonl"
    : >"$report_dir/skipped-sites.txt"

    # Select only eligible entries with a unique site identity and path.
    php -r '
        $sites = $paths = $eligible = [];
        foreach (file($argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $site = $row["site"] ?? "";
            $path = $row["site_path"] ?? "";
            $url = $row["site_url"] ?? $site;
            if (($row["mode"] ?? null) !== "check-only" || !is_string($site) || $site === ""
                || !is_string($path) || substr($path, 0, 1) !== "/"
                || !is_string($url) || $url === "" || strpbrk($site . $path . $url, "\t\r\n") !== false) {
                fwrite(STDERR, "Invalid entry in the check report.\n");
                exit(1);
            }
            $sites[$site] = ($sites[$site] ?? 0) + 1;
            $paths[$path] = ($paths[$path] ?? 0) + 1;
            if (($row["status"] ?? null) === "eligible") {
                $eligible[$site] = [$path, $url];
            }
        }
        foreach ($eligible as $site => [$path, $url]) {
            if ($sites[$site] === 1 && $paths[$path] === 1) {
                echo $site, "\t", $path, "\t", $url, PHP_EOL;
            }
        }
    ' "$check_dir/results.jsonl" >"$report_dir/sites-to-apply.tsv"

    selected=$(wc -l <"$report_dir/sites-to-apply.tsv")
    printf 'Check report: %s/results.jsonl\n' "$check_dir"
    printf 'Eligible sites selected: %d\n' "$selected"
    if (( selected > 0 )); then
        awk -F '\t' '{ print "  " $3 }' "$report_dir/sites-to-apply.tsv"
        printf 'Type apply to confirm: '
        if ! IFS= read -r confirmation || [[ $confirmation != apply ]]; then
            printf 'Cancelled. No licenses changed.\n'
            exit 0
        fi

        while IFS=$'\t' read -r checked_site site_path _; do
            if ! run_site "$site_path" check-only "$report_dir/recheck.jsonl"; then
                printf '%s\n' "$site_path" >>"$report_dir/failed-sites.txt"
                continue
            fi

            if ! php -r '
                $row = json_decode(stream_get_contents(STDIN), true);
                exit(($row["status"] ?? "") === "eligible" && ($row["site"] ?? "") === $argv[1] ? 0 : 1);
            ' "$checked_site" <<<"$site_result"; then
                printf '%s\n' "$site_path" >>"$report_dir/skipped-sites.txt"
                continue
            fi

            if ! run_site "$site_path" apply "$report_dir/results.jsonl"; then
                printf '%s\n' "$site_path" >>"$report_dir/failed-sites.txt"
            fi
        done <"$report_dir/sites-to-apply.tsv"
    fi
fi

publish_report
