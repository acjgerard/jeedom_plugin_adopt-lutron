#!/bin/bash
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
root_dir=/var/lib/jeedom/adoptlutron
check="$(dirname "$0")/check.py"
apt-get update
apt-get install -y --no-install-recommends python3
if ! command -v avahi-browse >/dev/null; then
    apt-get install -y --no-install-recommends avahi-utils || echo "Découverte mDNS indisponible. La saisie par IP reste disponible."
fi
if ! /usr/bin/python3 -c 'import sys; sys.exit(sys.version_info < (3, 11))'; then
    /usr/bin/python3 -B "$check" base
    echo "LIP et démonstration prêts. Pour LEAP, prévoir Python 3.11 ou supérieur."
    exit 0
fi
apt-get install -y --no-install-recommends python3-cryptography
if apt-cache show python3-orjson >/dev/null 2>&1; then
    apt-get install -y --no-install-recommends python3-orjson
fi
if /usr/bin/python3 -B "$check" leap >/dev/null 2>&1 && [ ! -x "$root_dir/venv/bin/python" ]; then
    echo "Dépendances LEAP opérationnelles."
    exit 0
fi
apt-get install -y --no-install-recommends python3-venv
install -d -m 755 "$root_dir"
/usr/bin/python3 -m venv --system-site-packages "$root_dir/venv"
"$root_dir/venv/bin/python" -m pip install --disable-pip-version-check 'orjson>=3.9,<4'
"$root_dir/venv/bin/python" -B "$check" leap
echo "Dépendances LEAP opérationnelles."
