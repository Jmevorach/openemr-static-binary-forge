#!/usr/bin/env bash
# Shared Apache CGI/FPM extraction, configuration, verification, Docker, and benchmarking helpers

if [[ -n "${FORGE_APACHE_LOADED:-}" ]]; then
    return 0
fi
FORGE_APACHE_LOADED=1

# shellcheck source=scripts/lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/common.sh"
# shellcheck source=scripts/lib/artifacts.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/artifacts.sh"

forge_extract_for_apache() {
    local platform_os="$1"
    local apache_subdir="$2"
    shift 2

    local platform_dir repo_root
    platform_dir="$(cd "${apache_subdir}/.." && pwd)"
    repo_root="$(forge_repo_root)"

    local output_dir="${platform_dir}/openemr-extracted"
    local auto_confirm="${AUTO_CONFIRM:-false}"

    while [[ $# -gt 0 ]]; do
        case "$1" in
            -y|--yes|--force) auto_confirm="true"; shift ;;
            *) output_dir="$1"; shift ;;
        esac
    done

    local php_cli phar_file
    php_cli="$(forge_find_sapi_binary cli "${platform_os}" "${platform_dir}" "${repo_root}")" || {
        forge_log_error "PHP CLI binary not found for ${platform_os} in ${platform_dir}"
        return 1
    }
    phar_file="$(forge_find_phar "${platform_dir}" "${repo_root}")" || {
        forge_log_error "OpenEMR PHAR archive not found in ${platform_dir}"
        return 1
    }

    if [[ -d "${output_dir}" && "${auto_confirm}" != "true" ]]; then
        local reply="y"
        read -r -p "Overwrite existing ${output_dir}? (y/N): " reply || reply="n"
        if [[ ! "${reply}" =~ ^[Yy]$ ]]; then
            forge_log_warn "Extraction cancelled"
            return 1
        fi
    fi

    local env_prefix=()
    if [[ -d "${platform_dir}/lib" ]]; then
        env_prefix=(env "LD_LIBRARY_PATH=${platform_dir}/lib:${LD_LIBRARY_PATH:-}")
    elif [[ -d "${platform_dir}/dist/lib" ]]; then
        env_prefix=(env "LD_LIBRARY_PATH=${platform_dir}/dist/lib:${LD_LIBRARY_PATH:-}")
    fi

    "${env_prefix[@]+"${env_prefix[@]}"}" "${php_cli}" -d memory_limit=2048M -d phar.readonly=0 "${repo_root}/bin/forge.php" extract-phar --phar "${phar_file}" --output "${output_dir}"
    forge_log_ok "OpenEMR extracted to ${output_dir}"
}

forge_cgi_wrapper() {
    local platform_os="$1"
    local search_dir="$2"
    local repo_root
    repo_root="$(forge_repo_root)"

    local cgi_bin="${PHP_CGI_BINARY:-}"
    if [[ -z "${cgi_bin}" ]]; then
        cgi_bin="$(forge_find_sapi_binary cgi "${platform_os}" "${search_dir}" "${repo_root}")" || {
            forge_log_error "PHP CGI binary not found for ${platform_os}"
            return 1
        }
    fi

    if [[ -n "${SCRIPT_FILENAME:-}" && "${SCRIPT_FILENAME}" == *".."* ]]; then
        printf "Status: 403 Forbidden\r\nContent-Type: text/plain\r\n\r\nForbidden\n"
        return 1
    fi

    if [[ -n "${DOCUMENT_ROOT:-}" && -n "${SCRIPT_FILENAME:-}" && "${SCRIPT_FILENAME}" != "${DOCUMENT_ROOT}"* ]]; then
        printf "Status: 403 Forbidden\r\nContent-Type: text/plain\r\n\r\nInvalid script path\n"
        return 1
    fi

    export REDIRECT_STATUS="${REDIRECT_STATUS:-200}"
    forge_exec "${cgi_bin}"
}

forge_default_apache_layout() {
    local platform_os="$1"
    case "${platform_os}" in
        macos) printf "/opt/homebrew/etc/httpd/extra|/opt/homebrew/var/log/httpd|_www|_www|8080\n" ;;
        freebsd) printf "/usr/local/etc/apache24/Includes|/var/log|www|www|80\n" ;;
        linux) printf "/etc/apache2/sites-available|/var/log/apache2|www-data|www-data|80\n" ;;
        *) forge_log_error "Unknown Apache platform: ${platform_os}"; return 1 ;;
    esac
}

forge_setup_apache() {
    local platform_os="$1"
    local mode="$2"
    local apache_subdir="$3"

    local platform_dir repo_root
    platform_dir="$(cd "${apache_subdir}/.." && pwd)"
    repo_root="$(forge_repo_root)"

    local layout default_conf_dir default_log_dir default_user default_group default_port
    layout="$(forge_default_apache_layout "${platform_os}")"
    IFS='|' read -r default_conf_dir default_log_dir default_user default_group default_port <<< "${layout}"

    local conf_dir="${FORGE_APACHE_CONF_DIR:-${default_conf_dir}}"
    local log_dir="${FORGE_APACHE_LOG_DIR:-${default_log_dir}}"
    local web_user="${FORGE_APACHE_USER:-${default_user}}"
    local web_group="${FORGE_APACHE_GROUP:-${default_group}}"
    local port="${FORGE_APACHE_PORT:-${default_port}}"
    local docroot="${FORGE_OPENEMR_DOCROOT:-${platform_dir}/openemr-extracted}"

    if [[ ! -d "${docroot}" ]]; then
        forge_log_error "Extracted OpenEMR directory not found at ${docroot}; run extract-openemr.sh first"
        return 1
    fi

    mkdir -p "${conf_dir}" "${log_dir}"

    if [[ "${mode}" == "cgi" ]]; then
        local cgi_dir="${docroot}/cgi-bin"
        mkdir -p "${cgi_dir}"
        cp -f "${apache_subdir}/php-wrapper.sh" "${cgi_dir}/php-wrapper.cgi"
        chmod +x "${cgi_dir}/php-wrapper.cgi"
        local conf_name="openemr.conf"
        [[ "${platform_os}" == "macos" ]] && conf_name="httpd-openemr-cgi.conf"
        forge_render_template "${repo_root}/config/apache/vhost-cgi.conf.tpl" "${conf_dir}/${conf_name}" "__PORT__" "${port}" "__DOCROOT__" "${docroot}" "__CGI_DIR__" "${cgi_dir}" "__LOG_DIR__" "${log_dir}"
    else
        local conf_name="openemr-fpm.conf"
        [[ "${platform_os}" == "macos" || "${platform_os}" == "freebsd" ]] && conf_name="httpd-openemr-fpm.conf"
        forge_render_template "${repo_root}/config/apache/vhost-fpm.conf.tpl" "${conf_dir}/${conf_name}" "__PORT__" "${port}" "__DOCROOT__" "${docroot}" "__LOG_DIR__" "${log_dir}"
        local fpm_conf_out="${FORGE_FPM_CONF_OUT:-${apache_subdir}/php-fpm.conf}"
        forge_render_template "${repo_root}/config/apache/php-fpm.conf.tpl" "${fpm_conf_out}" "__FPM_USER__" "${web_user}" "__FPM_GROUP__" "${web_group}"
    fi

    local a2enmod_bin="${FORGE_A2ENMOD_BIN:-a2enmod}"
    local a2ensite_bin="${FORGE_A2ENSITE_BIN:-a2ensite}"
    local a2enmod_path
    a2enmod_path="$(type -P "${a2enmod_bin}" 2>/dev/null || true)"
    if [[ "${platform_os}" == "linux" && -n "${a2enmod_path}" && -x "${a2enmod_path}" ]]; then
        if [[ "${mode}" == "cgi" ]]; then
            "${a2enmod_bin}" cgi actions rewrite
            "${a2ensite_bin}" openemr.conf
        else
            "${a2enmod_bin}" proxy proxy_fcgi rewrite
            "${a2ensite_bin}" openemr-fpm.conf
        fi
    fi

    local apachectl_bin="${FORGE_APACHECTL_BIN:-}"
    if [[ -z "${apachectl_bin}" ]]; then
        local a2ctl_name="${FORGE_APACHE2CTL_CANDIDATE:-apache2ctl}"
        local a2ctl_path
        a2ctl_path="$(type -P "${a2ctl_name}" 2>/dev/null || true)"
        if [[ -n "${a2ctl_path}" && -x "${a2ctl_path}" ]]; then
            apachectl_bin="${a2ctl_name}"
        else
            apachectl_bin="apachectl"
        fi
    fi

    local apachectl_path
    apachectl_path="$(type -P "${apachectl_bin}" 2>/dev/null || true)"
    if [[ -n "${apachectl_path}" && -x "${apachectl_path}" ]]; then
        "${apachectl_path}" configtest
    fi

    forge_log_ok "Apache ${mode} configuration written to ${conf_dir}"
}

forge_test_cgi_setup() {
    local platform_os="$1"
    local apache_subdir="$2"
    local platform_dir repo_root
    platform_dir="$(cd "${apache_subdir}/.." && pwd)"
    repo_root="$(forge_repo_root)"

    local cgi_bin
    cgi_bin="$(forge_find_sapi_binary cgi "${platform_os}" "${platform_dir}" "${repo_root}")" || {
        forge_log_error "PHP CGI binary missing for ${platform_os}"
        return 1
    }

    local env_prefix=()
    [[ -d "${platform_dir}/lib" ]] && env_prefix=(env "LD_LIBRARY_PATH=${platform_dir}/lib:${LD_LIBRARY_PATH:-}")
    "${env_prefix[@]+"${env_prefix[@]}"}" "${cgi_bin}" -v | head -1

    local docroot="${FORGE_OPENEMR_DOCROOT:-${platform_dir}/openemr-extracted}"
    if [[ ! -d "${docroot}" ]]; then
        forge_log_error "Extracted OpenEMR directory missing: ${docroot}"
        return 1
    fi
    forge_log_ok "CGI setup verified for ${platform_os}"
}

forge_test_fpm_setup() {
    local platform_os="$1"
    local apache_subdir="$2"
    local platform_dir repo_root
    platform_dir="$(cd "${apache_subdir}/.." && pwd)"
    repo_root="$(forge_repo_root)"

    local fpm_bin
    fpm_bin="$(forge_find_sapi_binary fpm "${platform_os}" "${platform_dir}" "${repo_root}")" || {
        forge_log_error "PHP-FPM binary missing for ${platform_os}"
        return 1
    }

    local env_prefix=()
    [[ -d "${platform_dir}/lib" ]] && env_prefix=(env "LD_LIBRARY_PATH=${platform_dir}/lib:${LD_LIBRARY_PATH:-}")
    "${env_prefix[@]+"${env_prefix[@]}"}" "${fpm_bin}" -v | head -1
    "${env_prefix[@]+"${env_prefix[@]}"}" "${fpm_bin}" -t -y "${apache_subdir}/php-fpm.conf"
    forge_log_ok "FPM setup verified for ${platform_os}"
}

forge_run_benchmark() {
    local default_url="$1"
    local url="${2:-${default_url}}"
    local concurrency="${3:-10}"
    local requests="${4:-100}"
    local ab_bin="${FORGE_AB_BIN:-ab}"

    if ! command -v "${ab_bin}" >/dev/null 2>&1; then
        forge_log_error "ApacheBench (${ab_bin}) is not installed"
        return 1
    fi

    "${ab_bin}" -n "${requests}" -c "${concurrency}" "${url}"
}

forge_run_apache_docker() {
    local platform_dir="$1"
    local arch="$2"
    local mode="$3"
    local host_port="$4"
    local docker_bin="${FORGE_DOCKER_BIN:-docker}"
    local repo_root
    repo_root="$(forge_repo_root)"

    local rel_dir
    rel_dir="$(basename "${platform_dir}")"
    local dockerfile="${platform_dir}/apache_${mode}/Dockerfile.docker"
    local image_tag="openemr-apache-${mode}-${arch}:latest"
    local container_name="openemr-apache-${mode}-${arch}"

    "${docker_bin}" build --platform "linux/${arch}" -t "${image_tag}" -f "${dockerfile}" "${repo_root}"
    "${docker_bin}" rm -f "${container_name}" >/dev/null 2>&1 || true
    forge_log_info "Starting ${container_name} on http://localhost:${host_port} (from ${rel_dir})..."
    "${docker_bin}" run --rm --platform "linux/${arch}" --name "${container_name}" -p "${host_port}:8080" "${image_tag}"
}
