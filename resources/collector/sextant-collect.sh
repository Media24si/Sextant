#!/usr/bin/env bash
#
# Sextant versions collector (SPEC §11.3).
#
# Reads the versions of the OS, kernel, nginx, PHP, MySQL and OpenSSL, plus
# basic machine facts (memory, filesystems, boot time, reboot required), and
# writes them to /var/lib/sextant/versions.json, which the server's
# versions.php hands to Sextant. Needs bash and coreutils only (no jq).
# Missing software is written as null; the script never fails because a
# program isn't installed.
#
# Install as root:
#   install -m 0755 sextant-collect.sh /usr/local/bin/sextant-collect
#   echo '17 * * * * root /usr/local/bin/sextant-collect' > /etc/cron.d/sextant
#   /usr/local/bin/sextant-collect

set -u

# Cron runs /etc/cron.d jobs with PATH=/usr/bin:/bin, and nginx and mysqld
# live in /usr/sbin: without this, every hourly run after the installer's
# first one reported them as not installed.
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

# Bump when this script or versions.php.stub changes; servers that report an
# older number show "Collector outdated" in Sextant (SPEC §11.8).
SEXTANT_COLLECTOR_VERSION=7

# Where versions.json goes; versions.php reads it from here. The file is
# readable by everyone (0644), so versions.php works whichever user its
# PHP-FPM pool runs as. It holds only software versions and machine facts
# that any local user can read anyway (free, df, uptime).
SEXTANT_DIR="${SEXTANT_DIR:-/var/lib/sextant}"
SEXTANT_FILE="${SEXTANT_DIR}/versions.json"

# JSON string, or null for an empty value.
json_string() {
    local value="$1"

    if [ -z "$value" ]; then
        printf 'null'
        return
    fi

    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    value="${value//$'\n'/ }"
    value="${value//$'\r'/}"
    value="${value//$'\t'/ }"
    printf '"%s"' "$value"
}

# The installed version of a Debian package, or nothing.
package_version() {
    if command -v dpkg-query >/dev/null 2>&1; then
        # shellcheck disable=SC2016 # ${Version} is dpkg-query's field, not a shell variable.
        dpkg-query -W -f='${Version}' "$1" 2>/dev/null || true
    fi
}

# The first package of a pattern that's installed, e.g. mysql-server-core-*.
first_package_version() {
    if command -v dpkg-query >/dev/null 2>&1; then
        # shellcheck disable=SC2016 # dpkg-query's fields, not shell variables.
        dpkg-query -W -f='${Status} ${Version}\n' "$1" 2>/dev/null \
            | while read -r _ _ status version; do
                if [ "$status" = "installed" ]; then
                    printf '%s' "$version"
                    break
                fi
            done
    fi
}

# The leading version number in a string, e.g. "nginx/1.26.2 (Ubuntu)" -> 1.26.2.
leading_version() {
    local text="$1"

    if [[ "$text" =~ ([0-9]+(\.[0-9]+)+[a-z]?) ]]; then
        printf '%s' "${BASH_REMATCH[1]}"
    fi
}

# {"version": …, "package": …}, or null when there's no version.
version_object() {
    local version="$1" package="$2"

    if [ -z "$version" ]; then
        printf 'null'
        return
    fi

    printf '{ "version": %s, "package": %s }' "$(json_string "$version")" "$(json_string "$package")"
}

os_json() {
    local id="" version_id="" pretty_name=""

    if [ -r /etc/os-release ]; then
        # shellcheck disable=SC1091
        id="$(. /etc/os-release && printf '%s' "${ID:-}")"
        # shellcheck disable=SC1091
        version_id="$(. /etc/os-release && printf '%s' "${VERSION_ID:-}")"
        # shellcheck disable=SC1091
        pretty_name="$(. /etc/os-release && printf '%s' "${PRETTY_NAME:-}")"
    fi

    if [ -z "$id" ]; then
        printf 'null'
        return
    fi

    printf '{ "id": %s, "version_id": %s, "pretty_name": %s }' \
        "$(json_string "$id")" "$(json_string "$version_id")" "$(json_string "$pretty_name")"
}

kernel_json() {
    printf '{ "version": %s }' "$(json_string "$(uname -r 2>/dev/null || true)")"
}

nginx_json() {
    local version=""

    if command -v nginx >/dev/null 2>&1; then
        version="$(leading_version "$(nginx -v 2>&1 || true)")"
    fi

    version_object "$version" "$(package_version nginx)"
}

# One entry per PHP branch found as /usr/bin/phpX.Y or /usr/sbin/php-fpmX.Y.
php_json() {
    local branches=() seen=" " binary branch entries="" first=1

    for binary in /usr/bin/php[0-9].[0-9] /usr/sbin/php-fpm[0-9].[0-9]; do
        [ -x "$binary" ] || continue
        branch="${binary##*php}"
        branch="${branch#-fpm}"

        if [[ "$seen" != *" ${branch} "* ]]; then
            branches+=("$branch")
            seen+="${branch} "
        fi
    done

    for branch in "${branches[@]+"${branches[@]}"}"; do
        local version="" cli=false fpm=false package=""

        if [ -x "/usr/bin/php${branch}" ]; then
            cli=true
            version="$("/usr/bin/php${branch}" -r 'echo PHP_VERSION;' 2>/dev/null || true)"
            package="$(package_version "php${branch}-cli")"
        fi

        if [ -x "/usr/sbin/php-fpm${branch}" ]; then
            fpm=true

            if [ -z "$version" ]; then
                version="$(leading_version "$("/usr/sbin/php-fpm${branch}" -v 2>/dev/null | head -n 1 || true)")"
            fi

            if [ -z "$package" ]; then
                package="$(package_version "php${branch}-fpm")"
            fi
        fi

        [ -n "$version" ] || continue

        if [ "$first" -eq 0 ]; then
            entries+=", "
        fi

        first=0
        entries+="$(printf '{ "branch": %s, "version": %s, "cli": %s, "fpm": %s, "package": %s }' \
            "$(json_string "$branch")" "$(json_string "$version")" "$cli" "$fpm" "$(json_string "$package")")"
    done

    printf '[%s]' "$entries"
}

mysql_json() {
    local version=""

    # --no-defaults (it must come first) stops mysqld from reading option
    # files: AppArmor's mysqld profile denies root's ~/.my.cnf, and every
    # hourly run logged a DENIED audit line for it.
    if command -v mysqld >/dev/null 2>&1; then
        version="$(leading_version "$(mysqld --no-defaults --version 2>/dev/null || true)")"
    fi

    version_object "$version" "$(first_package_version 'mysql-server-core-*')"
}

openssl_json() {
    local version=""

    if command -v openssl >/dev/null 2>&1; then
        version="$(leading_version "$(openssl version 2>/dev/null || true)")"
    fi

    version_object "$version" "$(package_version openssl)"
}

# A non-negative integer, or null.
json_int() {
    if [[ "$1" =~ ^[0-9]+$ ]]; then
        printf '%s' "$1"
    else
        printf 'null'
    fi
}

# Total and available memory from /proc/meminfo, in bytes.
memory_json() {
    local key value total="" available=""

    if [ -r /proc/meminfo ]; then
        while read -r key value _; do
            case "$key" in
                MemTotal:) total="$value" ;;
                MemAvailable:) available="$value" ;;
            esac
        done </proc/meminfo
    fi

    if [[ ! "$total" =~ ^[0-9]+$ ]]; then
        printf 'null'
        return
    fi

    if [[ "$available" =~ ^[0-9]+$ ]]; then
        available=$((available * 1024))
    fi

    printf '{ "total_bytes": %s, "available_bytes": %s }' "$((total * 1024))" "$(json_int "$available")"
}

# Every real filesystem (no tmpfs, overlay, snaps, …), once per device so
# bind mounts don't repeat it, at most 30. GNU df; a hung network mount
# can't stall the run for longer than the timeout.
filesystems_json() {
    local source fstype size used avail itotal iused target entries="" seen=" " count=0

    if ! command -v df >/dev/null 2>&1; then
        printf 'null'
        return
    fi

    while read -r source fstype size used avail itotal iused target; do
        [[ "$size" =~ ^[0-9]+$ ]] || continue
        [ "$size" -gt 0 ] || continue
        [ -n "$target" ] || continue
        [[ "$seen" != *" ${source} "* ]] || continue
        seen+="${source} "

        if [ "$count" -gt 0 ]; then
            entries+=", "
        fi

        count=$((count + 1))
        entries+="$(printf '{ "mount": %s, "device": %s, "type": %s, "size_bytes": %s, "used_bytes": %s, "available_bytes": %s, "inodes_total": %s, "inodes_used": %s }' \
            "$(json_string "$target")" "$(json_string "$source")" "$(json_string "$fstype")" \
            "$(json_int "$size")" "$(json_int "$used")" "$(json_int "$avail")" "$(json_int "$itotal")" "$(json_int "$iused")")"

        [ "$count" -lt 30 ] || break
    done < <(timeout 30 df -B1 --output=source,fstype,size,used,avail,itotal,iused,target \
        -x tmpfs -x devtmpfs -x overlay -x squashfs -x efivarfs -x nsfs -x fuse.lxcfs -x ramfs 2>/dev/null || true)

    printf '[%s]' "$entries"
}

# When the machine booted, from btime in /proc/stat.
boot_json() {
    local key value btime=""

    if [ -r /proc/stat ]; then
        while read -r key value _; do
            if [ "$key" = "btime" ]; then
                btime="$value"
                break
            fi
        done </proc/stat
    fi

    if [[ ! "$btime" =~ ^[0-9]+$ ]]; then
        printf 'null'
        return
    fi

    printf '{ "booted_at": %s }' "$(json_string "$(date -u -d "@${btime}" +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || true)")"
}

# Debian and Ubuntu's /var/run/reboot-required, with the packages that asked
# for it (at most 50). null on systems without dpkg, which don't write it.
reboot_required_json() {
    local flag=/var/run/reboot-required packages_file=/var/run/reboot-required.pkgs since package packages="" first=1

    if ! command -v dpkg-query >/dev/null 2>&1; then
        printf 'null'
        return
    fi

    if [ ! -e "$flag" ]; then
        printf '{ "required": false, "since": null, "packages": [] }'
        return
    fi

    since="$(date -u -r "$flag" +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || true)"

    if [ -r "$packages_file" ]; then
        while read -r package; do
            [ -n "$package" ] || continue

            if [ "$first" -eq 0 ]; then
                packages+=", "
            fi

            first=0
            packages+="$(json_string "$package")"
        done < <(sort -u "$packages_file" 2>/dev/null | head -n 50)
    fi

    printf '{ "required": true, "since": %s, "packages": [%s] }' "$(json_string "$since")" "$packages"
}

main() {
    local temp

    mkdir -p "$SEXTANT_DIR" || exit 1
    chmod 0755 "$SEXTANT_DIR"
    temp="$(mktemp "${SEXTANT_DIR}/versions.json.XXXXXX")" || exit 1

    {
        printf '{\n'
        printf '  "schema": 1,\n'
        printf '  "collector_version": %s,\n' "$SEXTANT_COLLECTOR_VERSION"
        printf '  "generated_at": %s,\n' "$(json_string "$(date -u +%Y-%m-%dT%H:%M:%SZ)")"
        printf '  "hostname": %s,\n' "$(json_string "$(hostname 2>/dev/null || true)")"
        printf '  "os": %s,\n' "$(os_json)"
        printf '  "kernel": %s,\n' "$(kernel_json)"
        printf '  "nginx": %s,\n' "$(nginx_json)"
        printf '  "php": %s,\n' "$(php_json)"
        printf '  "mysql": %s,\n' "$(mysql_json)"
        printf '  "openssl": %s,\n' "$(openssl_json)"
        printf '  "memory": %s,\n' "$(memory_json)"
        printf '  "filesystems": %s,\n' "$(filesystems_json)"
        printf '  "boot": %s,\n' "$(boot_json)"
        printf '  "reboot_required": %s\n' "$(reboot_required_json)"
        printf '}\n'
    } >"$temp"

    chmod 0644 "$temp"

    # Atomic: readers see the old file or the new one, never half of one.
    mv -f "$temp" "$SEXTANT_FILE"
}

main "$@"
