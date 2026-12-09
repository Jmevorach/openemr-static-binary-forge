#!/usr/bin/env bash
# Entrypoint: linux_arm64/docker-entrypoint.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/runners.sh
source "${SCRIPT_DIR}/../scripts/lib/runners.sh"
forge_docker_entrypoint "$@"
