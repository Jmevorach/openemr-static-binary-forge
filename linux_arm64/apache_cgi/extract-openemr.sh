#!/usr/bin/env bash
# Entrypoint: linux_arm64/apache_cgi/extract-openemr.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_extract_for_apache linux "${SCRIPT_DIR}" "$@"
