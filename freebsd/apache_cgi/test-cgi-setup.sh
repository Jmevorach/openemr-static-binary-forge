#!/usr/bin/env bash
# Entrypoint: freebsd/apache_cgi/test-cgi-setup.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_test_cgi_setup freebsd "${SCRIPT_DIR}"
