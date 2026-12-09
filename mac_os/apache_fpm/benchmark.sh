#!/usr/bin/env bash
# Entrypoint: mac_os/apache_fpm/benchmark.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_run_benchmark "http://localhost:8080/test.php" "$@"
