#!/usr/bin/env bash
# Shared web server, FPM, and Docker runtime launchers

if [[ -n "${FORGE_RUNNERS_LOADED:-}" ]]; then
    return 0
fi
FORGE_RUNNERS_LOADED=1

# shellcheck source=scripts/lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/common.sh"
# shellcheck source=scripts/lib/artifacts.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/artifacts.sh"

forge_run_builtin_server() {
    local platform_os="$1"
    local platform_dir="$2"
    local port="${3:-${OPENEMR_PORT:-8080}}"
    local repo_root
    repo_root="$(forge_repo_root)"

    local php_cli phar_file
    php_cli="$(forge_find_sapi_binary cli "${platform_os}" "${platform_dir}" "${repo_root}")" || {
        forge_log_error "Could not find PHP CLI binary for ${platform_os} in ${platform_dir}"
        return 1
    }
    phar_file="$(forge_find_phar "${platform_dir}" "${repo_root}")" || {
        forge_log_error "Could not find OpenEMR PHAR archive in ${platform_dir}"
        return 1
    }

    local extract_dir="${FORGE_EXTRACT_DIR:-${platform_dir}/openemr-extracted}"
    local env_prefix=()
    if [[ -d "${platform_dir}/lib" ]]; then
        env_prefix=(env "LD_LIBRARY_PATH=${platform_dir}/lib:${LD_LIBRARY_PATH:-}")
    elif [[ -d "${platform_dir}/dist/lib" ]]; then
        env_prefix=(env "LD_LIBRARY_PATH=${platform_dir}/dist/lib:${LD_LIBRARY_PATH:-}")
    fi

    if [[ ! -f "${extract_dir}/interface/main/main_screen.php" ]]; then
        forge_log_info "Extracting OpenEMR PHAR to ${extract_dir}..."
        "${env_prefix[@]+"${env_prefix[@]}"}" "${php_cli}" -d memory_limit=2048M -d phar.readonly=0 "${repo_root}/bin/forge.php" extract-phar --phar "${phar_file}" --output "${extract_dir}"
    fi

    local ini_args=()
    if [[ -f "${platform_dir}/php.ini" ]]; then
        ini_args=(-c "${platform_dir}/php.ini")
    fi

    export OPENEMR_WEB_ROOT="${extract_dir}"
    forge_log_ok "Starting OpenEMR built-in development server at http://localhost:${port}"
    forge_exec "${env_prefix[@]+"${env_prefix[@]}"}" "${php_cli}" "${ini_args[@]+"${ini_args[@]}"}" -S "0.0.0.0:${port}" -t "${extract_dir}" "${repo_root}/freebsd/router.php"
}

forge_run_linux_compose() {
    local platform_dir="$1"
    local arch="$2"
    local port="${3:-${OPENEMR_PORT:-8080}}"
    local docker_bin="${FORGE_DOCKER_BIN:-docker}"
    local repo_root
    repo_root="$(forge_repo_root)"

    if ! "${docker_bin}" info >/dev/null 2>&1; then
        forge_log_error "Docker is not running"
        return 1
    fi

    local cli_bin phar_file micro_bin
    cli_bin="$(forge_find_sapi_binary cli linux "${platform_dir}" "${repo_root}")" || {
        forge_log_error "Missing Linux (${arch}) PHP CLI binary in ${platform_dir}"
        return 1
    }
    micro_bin="$(forge_find_micro_binary linux "${platform_dir}" "${repo_root}")" || {
        forge_log_error "Missing Linux (${arch}) OpenEMR binary in ${platform_dir}"
        return 1
    }
    phar_file="$(forge_find_phar "${platform_dir}" "${repo_root}")" || {
        forge_log_error "Missing OpenEMR PHAR in ${platform_dir}"
        return 1
    }

    forge_log_info "Using ${micro_bin}, ${cli_bin}, and ${phar_file}"
    export OPENEMR_PORT="${port}"
    "${docker_bin}" compose --project-directory "${platform_dir}" -f "${platform_dir}/docker-compose.yml" up --build --remove-orphans
}

forge_run_fpm() {
    local platform_os="$1"
    local platform_dir="$2"
    local fpm_conf="${FORGE_FPM_CONF_OVERRIDE:-$3}"
    local repo_root
    repo_root="$(forge_repo_root)"

    local sys_fpm="${FORGE_SYSTEM_FPM_BIN:-/usr/local/bin/php-fpm}"
    local fpm_bin
    fpm_bin="$(forge_find_sapi_binary fpm "${platform_os}" "${platform_dir}" "${repo_root}")" || {
        if [[ -x "${sys_fpm}" ]]; then
            fpm_bin="${sys_fpm}"
        else
            forge_log_error "Could not find PHP-FPM binary for ${platform_os}"
            return 1
        fi
    }

    if [[ ! -f "${fpm_conf}" ]]; then
        forge_log_error "PHP-FPM configuration file missing: ${fpm_conf}"
        return 1
    fi

    local args=(-y "${fpm_conf}" -R)
    if [[ -f "${platform_dir}/php.ini" ]]; then
        args=(-c "${platform_dir}/php.ini" "${args[@]}")
    fi

    local env_prefix=()
    if [[ -d "${platform_dir}/lib" ]]; then
        env_prefix=(env "LD_LIBRARY_PATH=${platform_dir}/lib:${LD_LIBRARY_PATH:-}")
    fi

    forge_log_info "Starting PHP-FPM using ${fpm_conf}..."
    forge_exec "${env_prefix[@]+"${env_prefix[@]}"}" "${fpm_bin}" "${args[@]}"
}

forge_docker_entrypoint_wrapper() {
    local extract_dir="${FORGE_WRAPPER_EXTRACT_DIR:-$1}"
    local target_user="$2"
    shift 2
    local gosu_bin="${FORGE_GOSU_BIN:-gosu}"
    local chown_bin="${FORGE_CHOWN_BIN:-chown}"

    mkdir -p "${extract_dir}"
    chmod 755 "$(dirname "${extract_dir}")"
    "${chown_bin}" -R "${target_user}:${target_user}" "${extract_dir}"
    forge_exec "${gosu_bin}" "${target_user}" "$@"
}

forge_docker_entrypoint() {
    local phar_path="${1:-/usr/local/share/openemr.phar}"
    local extract_dir="${2:-/app/openemr-extracted}"
    local port="${3:-${OPENEMR_PORT:-8080}}"
    local php_bin="${FORGE_PHP_BIN:-/usr/local/bin/php}"
    local repo_root
    repo_root="$(forge_repo_root)"

    mkdir -p "${extract_dir}"
    if [[ ! -f "${extract_dir}/interface/main/main_screen.php" ]]; then
        forge_log_info "Extracting ${phar_path} into ${extract_dir}..."
        "${php_bin}" -d memory_limit=2048M -d phar.readonly=0 "${repo_root}/bin/forge.php" extract-phar --phar "${phar_path}" --output "${extract_dir}" --keep-existing
    fi

    local ini_args=()
    local container_ini="${FORGE_CONTAINER_PHP_INI:-/usr/local/etc/php/php.ini}"
    if [[ -f "${container_ini}" ]]; then
        ini_args=(-c "${container_ini}")
    fi

    export OPENEMR_WEB_ROOT="${extract_dir}"
    forge_exec "${php_bin}" "${ini_args[@]+"${ini_args[@]}"}" -S "0.0.0.0:${port}" -t "${extract_dir}" "${repo_root}/freebsd/router.php"
}
