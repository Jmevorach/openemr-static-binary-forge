#!/usr/bin/env bash
# Entrypoint: linux_arm64/apache_fpm/run-fpm-docker.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_run_apache_docker "$(cd "${SCRIPT_DIR}/.." && pwd)" arm64 fpm 8081
