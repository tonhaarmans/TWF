#!/usr/bin/env bash
set -euo pipefail
root="$(mktemp -d)"
trap 'if [[ -n "${server:-}" ]]; then kill "$server" 2>/dev/null || true; fi; rm -rf "$root"' EXIT
mkdir -p "$root/remote/site"
printf old > "$root/remote/site/index.html"
printf same > "$root/remote/site/keep.html"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=127.0.0.1' -addext 'subjectAltName=IP:127.0.0.1' -keyout "$root/key.pem" -out "$root/cert.pem" 2>/dev/null
export TWF_TEST_ROOT="$root" CURL_CA_BUNDLE="$root/cert.pem"
python3 -m venv "$root/venv"
"$root/venv/bin/pip" -q install pyftpdlib==2.1.0 pyopenssl
"$root/venv/bin/python" - <<'PY' &
import os
from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.handlers import TLS_FTPHandler
from pyftpdlib.servers import FTPServer
root=os.environ['TWF_TEST_ROOT']
a=DummyAuthorizer()
a.add_user('twf-test','fixture-password',root+'/remote',perm='elradfmwMT')
h=TLS_FTPHandler
h.authorizer=a
h.certfile=root+'/cert.pem'
h.keyfile=root+'/key.pem'
h.tls_control_required=True
h.tls_data_required=True
FTPServer(('127.0.0.1',21212),h).serve_forever()
PY
server=$!
for i in {1..30}; do
 if curl --silent --show-error --ssl-reqd --user twf-test:fixture-password 'ftp://127.0.0.1:21212/site/' >/dev/null 2>&1; then break; fi
 sleep 1
done
php tests/publish-ftps.php
