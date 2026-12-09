#!/usr/bin/env bash
# Entrypoint: freebsd/apache_fpm/extract-openemr.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
AUTO_CONFIRM=true forge_extract_for_apache freebsd "${SCRIPT_DIR}" "$@"
