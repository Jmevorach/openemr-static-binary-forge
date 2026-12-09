#!/usr/bin/env bash
# Entrypoint: mac_os/build-macos.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/build_spc.sh
source "${SCRIPT_DIR}/../scripts/lib/build_spc.sh"
forge_build_spc_cli --os macos --arch "${FORGE_MACOS_ARCH:-$(uname -m)}" --output-dir "${SCRIPT_DIR}" --copy-to-root "$@"
