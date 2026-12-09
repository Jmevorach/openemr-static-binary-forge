#!/usr/bin/env bash
# Entrypoint: mac_os/apache_cgi/test-cgi-setup.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_test_cgi_setup macos "${SCRIPT_DIR}"
