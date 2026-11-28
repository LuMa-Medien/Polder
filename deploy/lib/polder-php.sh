# shellcheck shell=bash
# Polder – PHP-Version des Servers (für Pool, Socket, systemd-Unit und Skripte).
# Wird eingebunden (source) von install.sh, polder-update, polder-storage-add und polder-healthcheck.
#
# polder_php_version [cli]  gibt die Version aus ("8.4"):
#   1. $PHP_VERSION (Umgebung bzw. Option beim Installieren)
#   2. die Version des vorhandenen Polder-Pools (/etc/php/<Version>/fpm/pool.d/polder.conf)
#   3. mit Argument "cli": die Version des installierten php (Skripte auf einem fertigen Server)
#   4. Standard 8.4 (Debian 13)
polder_php_version() {
    local f v=""
    if [[ -n ${PHP_VERSION:-} ]]; then
        printf '%s' "$PHP_VERSION"
        return 0
    fi
    for f in /etc/php/*/fpm/pool.d/polder.conf; do
        [[ -f $f ]] || continue
        v=${f#/etc/php/}
        v=${v%%/*}
    done
    if [[ -z $v && ${1:-} == cli ]] && command -v php >/dev/null 2>&1; then
        v=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null || true)
    fi
    printf '%s' "${v:-8.4}"
}
