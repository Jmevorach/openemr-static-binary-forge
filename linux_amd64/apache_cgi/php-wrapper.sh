#!/usr/bin/env bash
# Entrypoint: linux_amd64/apache_cgi/php-wrapper.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_cgi_wrapper linux "$(cd "${SCRIPT_DIR}/.." && pwd)"
