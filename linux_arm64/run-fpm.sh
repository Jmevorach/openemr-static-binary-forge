#!/usr/bin/env bash
# Entrypoint: linux_arm64/run-fpm.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/runners.sh
source "${SCRIPT_DIR}/../scripts/lib/runners.sh"
forge_run_fpm linux "${SCRIPT_DIR}" "${SCRIPT_DIR}/apache_fpm/php-fpm.conf"
