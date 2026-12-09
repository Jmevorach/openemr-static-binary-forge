#!/usr/bin/env bash
# Shared core utilities for OpenEMR Static Binary Forge

if [[ -n "${FORGE_COMMON_LOADED:-}" ]]; then
    return 0
fi
FORGE_COMMON_LOADED=1

FORGE_COLOR_RED='\033[0;31m'
FORGE_COLOR_GREEN='\033[0;32m'
FORGE_COLOR_YELLOW='\033[1;33m'
FORGE_COLOR_NC='\033[0m'

# Pinned upstream artifact overrides (monitored monthly by RepoPinInventory / UpstreamVersionChecker)
export FORGE_DEFAULT_IMAGICK_REF="892c82d3ae3cbdc88d7949e0bab089f64313ed86"
export FORGE_DEFAULT_PHPREDIS_REF="6.4.0RC3"
export FORGE_DEFAULT_LIBTIFF_TAG="v4.7.2"

forge_repo_root() {
    local lib_dir
    lib_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    cd "${lib_dir}/../.." && pwd
}

forge_log_info() {
    printf "%b%s%b\n" "${FORGE_COLOR_YELLOW}" "$*" "${FORGE_COLOR_NC}"
}

forge_log_ok() {
    printf "%b%s%b\n" "${FORGE_COLOR_GREEN}" "$*" "${FORGE_COLOR_NC}"
}

forge_log_warn() {
    printf "%bWARNING: %s%b\n" "${FORGE_COLOR_YELLOW}" "$*" "${FORGE_COLOR_NC}" >&2
}

forge_log_error() {
    printf "%bERROR: %s%b\n" "${FORGE_COLOR_RED}" "$*" "${FORGE_COLOR_NC}" >&2
}

forge_normalize_arch() {
    local raw="${1:-$(uname -m)}"
    case "${raw}" in
        x86_64|amd64) printf "amd64\n" ;;
        arm64|aarch64) printf "arm64\n" ;;
        *) forge_log_error "Unsupported architecture: ${raw}"; return 1 ;;
    esac
}

forge_spc_arch() {
    local norm
    norm="$(forge_normalize_arch "${1:-}")" || return 1
    case "${norm}" in
        amd64) printf "x86_64\n" ;;
        arm64) printf "aarch64\n" ;;
    esac
}

forge_detect_cores() {
    if [[ -n "${FORGE_CPU_CORES:-}" ]]; then
        printf "%s\n" "${FORGE_CPU_CORES}"
        return 0
    fi
    hash -r 2>/dev/null || true
    local nproc_path sysctl_path
    nproc_path="$(type -P "${FORGE_NPROC_BIN:-nproc}" 2>/dev/null || true)"
    if [[ -n "${nproc_path}" && -x "${nproc_path}" ]]; then
        "${nproc_path}"
        return 0
    fi
    sysctl_path="$(type -P "${FORGE_SYSCTL_BIN:-sysctl}" 2>/dev/null || true)"
    if [[ -n "${sysctl_path}" && -x "${sysctl_path}" ]]; then
        "${sysctl_path}" -n hw.ncpu 2>/dev/null || printf "2\n"
        return 0
    fi
    printf "2\n"
}

forge_detect_ram_gb() {
    if [[ -n "${FORGE_RAM_GB:-}" ]]; then
        printf "%s\n" "${FORGE_RAM_GB}"
        return 0
    fi
    local mem_file="${FORGE_MEMINFO_FILE:-/proc/meminfo}"
    if [[ -f "${mem_file}" ]]; then
        local kb
        kb="$(awk '/MemTotal/ {print $2; exit}' "${mem_file}")"
        printf "%s\n" "$(( ${kb:-8388608} / 1024 / 1024 ))"
        return 0
    fi
    hash -r 2>/dev/null || true
    local sysctl_path
    sysctl_path="$(type -P "${FORGE_SYSCTL_BIN:-sysctl}" 2>/dev/null || true)"
    if [[ -n "${sysctl_path}" && -x "${sysctl_path}" ]]; then
        local bytes
        bytes="$("${sysctl_path}" -n hw.memsize 2>/dev/null || printf "8589934592")"
        printf "%s\n" "$(( bytes / 1024 / 1024 / 1024 ))"
        return 0
    fi
    printf "8\n"
}

forge_parallel_jobs() {
    if [[ -n "${PARALLEL_JOBS:-}" ]]; then
        printf "%s\n" "${PARALLEL_JOBS}"
        return 0
    fi
    local cores
    cores="$(forge_detect_cores)"
    if [[ "${cores}" -lt 2 ]]; then
        printf "2\n"
        return 0
    fi
    printf "%s\n" "${cores}"
}

forge_composer_memory_limit() {
    if [[ -n "${COMPOSER_MEMORY_LIMIT:-}" ]]; then
        printf "%s\n" "${COMPOSER_MEMORY_LIMIT}"
        return 0
    fi
    local ram_gb limit
    ram_gb="$(forge_detect_ram_gb)"
    limit=$(( ram_gb / 2 ))
    if [[ "${limit}" -gt 4 ]]; then
        limit=4
    fi
    if [[ "${limit}" -lt 1 ]]; then
        limit=1
    fi
    printf "%sG\n" "${limit}"
}

forge_exec() {
    if [[ "${FORGE_NO_EXEC:-0}" == "1" ]]; then
        "$@"
        return $?
    fi
    exec "$@"
}

forge_retry() {
    local max_attempts="$1"
    local delay_sec="$2"
    shift 2
    local attempt=1
    while [[ "${attempt}" -le "${max_attempts}" ]]; do
        if "$@"; then
            return 0
        fi
        if [[ "${attempt}" -lt "${max_attempts}" ]]; then
            forge_log_warn "Attempt ${attempt}/${max_attempts} failed; retrying in ${delay_sec}s..."
            sleep "${delay_sec}"
        fi
        attempt=$(( attempt + 1 ))
    done
    return 1
}

forge_render_template() {
    local template_file="$1"
    local output_file="$2"
    shift 2
    mkdir -p "$(dirname "${output_file}")"
    cp -f "${template_file}" "${output_file}"
    while [[ $# -ge 2 ]]; do
        local key="$1"
        local val="$2"
        local escaped_val="${val//&/\\&}"
        sed "s|${key}|${escaped_val}|g" "${output_file}" > "${output_file}.tmp"
        mv -f "${output_file}.tmp" "${output_file}"
        shift 2
    done
}
