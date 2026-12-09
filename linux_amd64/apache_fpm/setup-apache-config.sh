#!/usr/bin/env bash
# Entrypoint: linux_amd64/apache_fpm/setup-apache-config.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_setup_apache linux fpm "${SCRIPT_DIR}"
