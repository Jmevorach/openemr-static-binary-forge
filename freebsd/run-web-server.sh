#!/usr/bin/env bash
# Entrypoint: freebsd/run-web-server.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/runners.sh
source "${SCRIPT_DIR}/../scripts/lib/runners.sh"
forge_run_builtin_server freebsd "${SCRIPT_DIR}" "$@"
