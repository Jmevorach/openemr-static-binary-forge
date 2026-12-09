#!/usr/bin/env bash
# Artifact discovery and binary verification helpers

if [[ -n "${FORGE_ARTIFACTS_LOADED:-}" ]]; then
    return 0
fi
FORGE_ARTIFACTS_LOADED=1

# shellcheck source=scripts/lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/common.sh"

forge_find_first_match() {
    local dir="$1"
    local pattern="$2"
    if [[ ! -d "${dir}" ]]; then
        return 1
    fi
    local match
    match="$(find "${dir}" -maxdepth 2 -type f -name "${pattern}" 2>/dev/null | sort | head -1)"
    if [[ -n "${match}" ]]; then
        printf "%s\n" "${match}"
        return 0
    fi
    return 1
}

forge_find_phar() {
    local primary_dir="$1"
    local fallback_dir="${2:-}"
    [[ "${FORGE_NO_FALLBACK_SEARCH:-0}" == "1" ]] && fallback_dir=""
    local found=""
    for dir in "${FORGE_ARTIFACT_SEARCH_DIR:-}" "${primary_dir}" "${primary_dir}/dist" "${fallback_dir}"; do
        [[ -z "${dir}" ]] && continue
        found="$(forge_find_first_match "${dir}" "openemr-*.phar" || true)"
        if [[ -z "${found}" && -f "${dir}/openemr.phar" ]]; then
            found="${dir}/openemr.phar"
        fi
        if [[ -n "${found}" ]]; then
            printf "%s\n" "${found}"
            return 0
        fi
    done
    return 1
}

forge_find_sapi_binary() {
    local sapi="$1"
    local platform_os="$2"
    local primary_dir="$3"
    local fallback_dir="${4:-}"
    [[ "${FORGE_NO_FALLBACK_SEARCH:-0}" == "1" ]] && fallback_dir=""
    local base_bin="php-${sapi}"
    if [[ "${sapi}" == "cli" ]]; then
        base_bin="php"
    fi

    for dir in "${FORGE_ARTIFACT_SEARCH_DIR:-}" "${primary_dir}" "${primary_dir}/dist" "${fallback_dir}"; do
        [[ -z "${dir}" ]] && continue
        local found=""
        found="$(forge_find_first_match "${dir}" "php-${sapi}-*-${platform_os}-*" || true)"
        if [[ -z "${found}" && -x "${dir}/bin/${base_bin}" ]]; then
            found="${dir}/bin/${base_bin}"
        fi
        if [[ -z "${found}" && -x "${dir}/${base_bin}-${platform_os}" ]]; then
            found="${dir}/${base_bin}-${platform_os}"
        fi
        if [[ -z "${found}" && -x "${dir}/${base_bin}" ]]; then
            found="${dir}/${base_bin}"
        fi
        if [[ -n "${found}" ]]; then
            printf "%s\n" "${found}"
            return 0
        fi
    done
    return 1
}

forge_find_micro_binary() {
    local platform_os="$1"
    local primary_dir="$2"
    local fallback_dir="${3:-}"
    [[ "${FORGE_NO_FALLBACK_SEARCH:-0}" == "1" ]] && fallback_dir=""
    for dir in "${FORGE_ARTIFACT_SEARCH_DIR:-}" "${primary_dir}" "${primary_dir}/dist" "${fallback_dir}"; do
        [[ -z "${dir}" ]] && continue
        local found=""
        found="$(forge_find_first_match "${dir}" "openemr-*-${platform_os}-*" || true)"
        if [[ -n "${found}" && "${found}" != *.tar.gz && "${found}" != *.phar ]]; then
            printf "%s\n" "${found}"
            return 0
        fi
        if [[ -x "${dir}/openemr" ]]; then
            printf "%s\n" "${dir}/openemr"
            return 0
        fi
    done
    return 1
}

forge_verify_built_sapis() {
    local output_dir="$1"
    local platform_os="$2"
    local arch="$3"
    local tag="$4"
    local expected_php_prefix="${5:-8.6}"
    local lib_dir="${6:-}"

    local cli_bin="${output_dir}/php-cli-${tag}-${platform_os}-${arch}"
    local cgi_bin="${output_dir}/php-cgi-${tag}-${platform_os}-${arch}"
    local fpm_bin="${output_dir}/php-fpm-${tag}-${platform_os}-${arch}"
    local phar_file="${output_dir}/openemr-${tag}.phar"

    for f in "${cli_bin}" "${cgi_bin}" "${fpm_bin}" "${phar_file}"; do
        if [[ ! -s "${f}" ]]; then
            forge_log_error "Expected build artifact missing or empty: ${f}"
            return 1
        fi
    done

    local env_prefix=()
    if [[ -n "${lib_dir}" && -d "${lib_dir}" ]]; then
        env_prefix=(env "LD_LIBRARY_PATH=${lib_dir}:${LD_LIBRARY_PATH:-}")
    fi

    local cli_ver cgi_ver fpm_ver
    cli_ver="$("${env_prefix[@]+"${env_prefix[@]}"}" "${cli_bin}" -v | head -1)"
    cgi_ver="$("${env_prefix[@]+"${env_prefix[@]}"}" "${cgi_bin}" -v | head -1)"
    fpm_ver="$("${env_prefix[@]+"${env_prefix[@]}"}" "${fpm_bin}" -v | head -1)"

    for ver_line in "${cli_ver}" "${cgi_ver}" "${fpm_ver}"; do
        if [[ "${ver_line}" != *"PHP ${expected_php_prefix}"* ]]; then
            forge_log_error "Unexpected PHP version output: ${ver_line} (expected PHP ${expected_php_prefix}*)"
            return 1
        fi
    done

    local modules
    modules="$("${env_prefix[@]+"${env_prefix[@]}"}" "${cli_bin}" -m)"
    for req_ext in bcmath curl intl mbstring mysqli openssl pcntl pdo_mysql phar soap sockets zip; do
        if ! printf "%s\n" "${modules}" | grep -qi "^${req_ext}$"; then
            forge_log_error "Built PHP CLI is missing required extension: ${req_ext}"
            return 1
        fi
    done

    local repo_root
    repo_root="$(forge_repo_root)"
    "${env_prefix[@]+"${env_prefix[@]}"}" "${cli_bin}" -d phar.readonly=0 "${repo_root}/bin/forge.php" verify-phar --phar "${phar_file}" --tag "${tag}"

    local exact_php
    exact_php="$("${env_prefix[@]+"${env_prefix[@]}"}" "${cli_bin}" -r 'echo PHP_VERSION;')"
    if [[ "${FORGE_WRITE_METADATA:-1}" == "1" ]]; then
        printf '{"os":"%s","arch":"%s","openemr_tag":"%s","php_version":"%s"}\n' "${platform_os}" "${arch}" "${tag}" "${exact_php}" > "${output_dir}/build-metadata.json"
    fi
    forge_log_ok "Verified ${platform_os}/${arch} SAPIs (PHP ${exact_php}) and OpenEMR ${tag} PHAR"
}
