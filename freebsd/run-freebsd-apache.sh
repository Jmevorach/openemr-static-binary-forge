#!/usr/bin/env bash
# Entrypoint: freebsd/run-freebsd-apache.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/freebsd_vm.sh
source "${SCRIPT_DIR}/../scripts/lib/freebsd_vm.sh"
forge_freebsd_vm_runner_cli apache_cgi "${SCRIPT_DIR}" "$@"
