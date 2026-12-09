#!/usr/bin/env bash
# Entrypoint: mac_os/apache_cgi/php-wrapper.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_cgi_wrapper macos "$(cd "${SCRIPT_DIR}/.." && pwd)"
