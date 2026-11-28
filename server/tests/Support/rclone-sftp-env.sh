#!/bin/bash
# Testumgebung für tests/Http/RcloneDirectTest.php (als root, braucht /dev/fuse, sshd, rclone ≥ 1.67):
# lokaler SFTP-Server (sshd, 127.0.0.1:2222) + zwei rclone-Mounts mit den Optionen aus deploy/rclone/{data,verify}.env
# und deploy/systemd/polder-storagebox@.service (ohne --allow-other).
#
#   RCLONE=/pfad/zu/rclone tests/Support/rclone-sftp-env.sh start <arbeitsverzeichnis>
#   POLDER_TEST_RCLONE_DATA=<dir>/mnt POLDER_TEST_RCLONE_VERIFY=<dir>/vmnt POLDER_TEST_RCLONE_REMOTE=<dir>/remote \
#     POLDER_TEST_RCLONE_CACHE=<dir>/cache-data vendor/bin/phpunit tests/Http/RcloneDirectTest.php
#   tests/Support/rclone-sftp-env.sh stop <arbeitsverzeichnis>
set -u
R=${2:?Arbeitsverzeichnis fehlt}
RCLONE=${RCLONE:-rclone}
case "${1:-start}" in
stop)
    fusermount3 -uz "$R/mnt" 2>/dev/null; fusermount3 -uz "$R/vmnt" 2>/dev/null
    pkill -f "mount :sftp:$R/remote" 2>/dev/null
    [ -f "$R/sshd.pid" ] && kill "$(cat "$R/sshd.pid")" 2>/dev/null
    exit 0 ;;
esac
mkdir -p "$R/remote" "$R/mnt" "$R/vmnt" "$R/cache-data" "$R/cache-verify" "$R/keys"
[ -f "$R/keys/host" ] || ssh-keygen -q -t ed25519 -N '' -f "$R/keys/host"
[ -f "$R/keys/user" ] || ssh-keygen -q -t ed25519 -N '' -f "$R/keys/user"
cp "$R/keys/user.pub" "$R/keys/authorized_keys"
chmod 600 "$R/keys/authorized_keys"
cat > "$R/sshd_config" <<EOF
Port 2222
ListenAddress 127.0.0.1
HostKey $R/keys/host
PidFile $R/sshd.pid
AuthorizedKeysFile $R/keys/authorized_keys
PasswordAuthentication no
PermitRootLogin prohibit-password
StrictModes no
UsePAM no
Subsystem sftp internal-sftp
EOF
mkdir -p /run/sshd
/usr/sbin/sshd -f "$R/sshd_config" -E "$R/sshd.log" || { echo "sshd startet nicht"; cat "$R/sshd.log"; exit 1; }
echo "[127.0.0.1]:2222 $(cut -d' ' -f1,2 "$R/keys/host.pub")" > "$R/known_hosts"

common=(--config=/dev/null --sftp-shell-type=unix --sftp-idle-timeout=45s --contimeout=20s --timeout=60s
    --low-level-retries=3 --retries=1 --default-permissions --log-level=NOTICE)
export RCLONE_SFTP_HOST=127.0.0.1 RCLONE_SFTP_PORT=2222 RCLONE_SFTP_USER=root
export RCLONE_SFTP_KEY_FILE=$R/keys/user RCLONE_SFTP_KNOWN_HOSTS_FILE=$R/known_hosts

# Daten-Mount wie deploy/rclone/data.env
( export RCLONE_SFTP_CONNECTIONS=4 RCLONE_SFTP_DISABLE_HASHCHECK=true RCLONE_VFS_CACHE_MODE=minimal RCLONE_VFS_WRITE_BACK=5s \
    RCLONE_VFS_CACHE_MAX_AGE=10m RCLONE_VFS_CACHE_MAX_SIZE=4G RCLONE_VFS_CACHE_MIN_FREE_SPACE=8G RCLONE_TRANSFERS=2 \
    RCLONE_BUFFER_SIZE=8M RCLONE_DIR_CACHE_TIME=5m RCLONE_POLL_INTERVAL=0 RCLONE_ATTR_TIMEOUT=1s RCLONE_UMASK=0007
  exec "$RCLONE" mount ":sftp:$R/remote" "$R/mnt" "${common[@]}" --cache-dir="$R/cache-data" --log-file="$R/rclone-data.log" ) &
# Prüf-Mount wie deploy/rclone/verify.env
( export RCLONE_SFTP_CONNECTIONS=2 RCLONE_SFTP_DISABLE_HASHCHECK=true RCLONE_READ_ONLY=true RCLONE_VFS_CACHE_MODE=off \
    RCLONE_DIRECT_IO=true RCLONE_BUFFER_SIZE=4M RCLONE_DIR_CACHE_TIME=1s RCLONE_POLL_INTERVAL=0 RCLONE_ATTR_TIMEOUT=0s RCLONE_UMASK=0007
  exec "$RCLONE" mount ":sftp:$R/remote" "$R/vmnt" "${common[@]}" --cache-dir="$R/cache-verify" --log-file="$R/rclone-verify.log" ) &
for i in $(seq 1 30); do
    mountpoint -q "$R/mnt" && mountpoint -q "$R/vmnt" && break
    sleep 1
done
mountpoint -q "$R/mnt" && mountpoint -q "$R/vmnt" || { echo "Mounts fehlen"; tail -5 "$R"/rclone-*.log; exit 1; }
mkdir -p "$R/mnt/data"
echo "Marker" > "$R/mnt/.polder-mount-marker"
echo "bereit: Daten $R/mnt, Prüfung $R/vmnt"
