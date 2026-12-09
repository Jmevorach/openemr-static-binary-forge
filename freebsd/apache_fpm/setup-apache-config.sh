#!/usr/bin/env bash
# Entrypoint: freebsd/apache_fpm/setup-apache-config.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_setup_apache freebsd fpm "${SCRIPT_DIR}"
