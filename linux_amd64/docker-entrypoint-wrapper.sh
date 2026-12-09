#!/usr/bin/env bash
# Entrypoint: linux_amd64/docker-entrypoint-wrapper.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/runners.sh
source "${SCRIPT_DIR}/../scripts/lib/runners.sh"
forge_docker_entrypoint_wrapper "/app/openemr-extracted" "openemr" "${SCRIPT_DIR}/docker-entrypoint.sh" "$@"
