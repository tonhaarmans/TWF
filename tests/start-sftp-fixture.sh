#!/usr/bin/env bash
set -euo pipefail
root="$(mktemp -d)"
mkdir "$root/remote"
printf old > "$root/remote/index.html"
printf same > "$root/remote/keep.html"
ssh-keygen -q -t ed25519 -N '' -f "$root/host"
ssh-keygen -q -t ed25519 -N '' -f "$root/client"
cp "$root/client.pub" "$root/authorized_keys"
chmod 600 "$root/authorized_keys"
sudo mkdir -p /run/sshd
printf 'Port 22222\nListenAddress 127.0.0.1\nHostKey %s/host\nAuthorizedKeysFile %s/authorized_keys\nStrictModes no\nPasswordAuthentication no\nPubkeyAuthentication yes\nPermitRootLogin no\nUsePAM yes\nAllowUsers %s\nSubsystem sftp internal-sftp\nPidFile %s/sshd.pid\n' "$root" "$root" "$USER" "$root" > "$root/sshd_config"
sudo /usr/sbin/sshd -f "$root/sshd_config" -E "$root/sshd.log"
trap 'sudo kill "$(cat "$root/sshd.pid")" || true; rm -rf "$root"' EXIT
export TWF_TEST_ROOT="$root"
php tests/publish-sftp.php
