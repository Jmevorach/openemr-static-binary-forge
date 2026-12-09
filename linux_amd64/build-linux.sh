#!/usr/bin/env bash
# Entrypoint: linux_amd64/build-linux.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/build_spc.sh
source "${SCRIPT_DIR}/../scripts/lib/build_spc.sh"
FORGE_LINUX_DOCKER="${FORGE_LINUX_DOCKER:-1}" forge_build_spc_cli --os linux --arch amd64 --output-dir "${SCRIPT_DIR}" --copy-to-root "$@"
