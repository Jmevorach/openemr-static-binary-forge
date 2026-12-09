#!/usr/bin/env bash
# Entrypoint: linux_amd64/apache_cgi/run-apache-docker.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/apache.sh
source "${SCRIPT_DIR}/../../scripts/lib/apache.sh"
forge_run_apache_docker "$(cd "${SCRIPT_DIR}/.." && pwd)" amd64 cgi 8080
