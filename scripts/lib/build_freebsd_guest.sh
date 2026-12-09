#!/usr/bin/env bash
# Native FreeBSD PHP + OpenEMR distribution builder (runs in CI FreeBSD VM or local QEMU guest)

set -euo pipefail

# shellcheck source=scripts/lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/common.sh"
# shellcheck source=scripts/lib/artifacts.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/artifacts.sh"
# shellcheck source=scripts/lib/stage_openemr.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/stage_openemr.sh"

forge_resolve_php_patch_version() {
    local requested="$1"
    if [[ "${requested}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
        printf "%s\n" "${requested}"
        return 0
    fi
    local curl_bin="${FORGE_CURL_BIN:-curl}"
    local json resolved
    json="$("${curl_bin}" -fsSL "https://www.php.net/releases/index.php?json&version=${requested}")"
    resolved="$(printf "%s" "${json}" | sed -n 's/.*"version":"\([0-9][0-9.]*\)".*/\1/p' | head -1)"
    if [[ -z "${resolved}" ]]; then
        forge_log_error "Failed resolving exact PHP patch version for ${requested}"
        return 1
    fi
    printf "%s\n" "${resolved}"
}

forge_install_freebsd_packages() {
    local need_staging="$1"
    local pkg_bin="${FORGE_PKG_BIN:-pkg}"
    export ASSUME_ALWAYS_YES=yes

    local pkgs=(autoconf automake bash bison bzip2 curl freetype2 gettext-runtime gettext-tools git gmake icu ImageMagick7 libiconv libjpeg-turbo libsodium libtool libxml2 libxslt libzip oniguruma openldap26-client openssl pkgconf png re2c sqlite3 webp wget)
    if [[ "${need_staging}" == "1" ]]; then
        pkgs+=(node npm)
    fi

    "${pkg_bin}" update
    "${pkg_bin}" install -y "${pkgs[@]}"
}

forge_ensure_composer_phar() {
    local work_dir="$1"
    local php_bin="$2"
    if [[ -n "${FORGE_COMPOSER_BIN:-}" && -x "${FORGE_COMPOSER_BIN}" ]]; then
        printf "%s\n" "${FORGE_COMPOSER_BIN}"
        return 0
    fi
    local curl_bin="${FORGE_CURL_BIN:-curl}"
    local composer_phar="${work_dir}/composer.phar"
    local composer_wrap="${work_dir}/composer-wrap.sh"
    mkdir -p "${work_dir}"
    local dl_cmd=("${curl_bin}" -fsSL -o "${composer_phar}" "${FORGE_COMPOSER_PHAR_URL:-https://getcomposer.org/download/latest-stable/composer.phar}")
    forge_retry 3 "${FORGE_RETRY_DELAY:-3}" "${dl_cmd[@]}"
    printf "#!/bin/sh\nexec \"%s\" \"%s\" \"\$@\"\n" "${php_bin}" "${composer_phar}" > "${composer_wrap}"
    chmod +x "${composer_wrap}"
    printf "%s\n" "${composer_wrap}"
}

forge_stage_pecl_extension() {
    local ext_name="$1"
    local php_src_dir="$2"
    local work_dir="$3"
    local custom_url="${4:-}"
    local curl_bin="${FORGE_CURL_BIN:-curl}"
    local tgz="${work_dir}/${ext_name}.tgz"
    local url="${custom_url:-${FORGE_PECL_BASE_URL:-https://pecl.php.net/get}/${ext_name}}"

    local dl_cmd=("${curl_bin}" -fsSL -o "${tgz}" "${url}")
    forge_retry 3 "${FORGE_RETRY_DELAY:-3}" "${dl_cmd[@]}"
    rm -rf "${php_src_dir}/ext/${ext_name}" "${work_dir}/pecl-${ext_name}"
    mkdir -p "${work_dir}/pecl-${ext_name}"
    tar -xzf "${tgz}" -C "${work_dir}/pecl-${ext_name}" --strip-components=1
    mv "${work_dir}/pecl-${ext_name}" "${php_src_dir}/ext/${ext_name}"
}

forge_bundle_freebsd_libs() {
    local dist_dir="$1"
    local ldd_bin="${FORGE_LDD_BIN:-ldd}"
    local lib_prefix="${FORGE_LOCAL_LIB_PREFIX:-/usr/local/}"
    mkdir -p "${dist_dir}/lib"

    local pass
    for pass in 1 2; do
        local targets=("${dist_dir}/bin/php" "${dist_dir}/bin/php-cgi" "${dist_dir}/bin/php-fpm")
        if [[ "${pass}" == "2" ]]; then
            targets=()
            local so_list
            so_list="$(find "${dist_dir}/lib" -maxdepth 1 -type f -name "*.so*" 2>/dev/null || true)"
            local so_file
            for so_file in ${so_list}; do
                targets+=("${so_file}")
            done
        fi

        local target
        for target in "${targets[@]+"${targets[@]}"}"; do
            [[ -f "${target}" ]] || continue
            local lib_list lib_path
            lib_list="$("${ldd_bin}" "${target}" 2>/dev/null | awk '/=>/ {print $3}')"
            for lib_path in ${lib_list}; do
                if [[ "${lib_path}" == "${lib_prefix}"* && -f "${lib_path}" ]]; then
                    local lib_name
                    lib_name="$(basename "${lib_path}")"
                    if [[ ! -f "${dist_dir}/lib/${lib_name}" ]]; then
                        cp -L "${lib_path}" "${dist_dir}/lib/${lib_name}"
                    fi
                fi
            done
        done
    done
}

forge_build_freebsd_native() {
    local openemr_tag="${OPENEMR_VERSION:-v8_6_0}"
    local php_input="${PHP_VERSION:-8.6}"
    local arch=""
    local output_dir=""
    local work_dir=""
    local existing_phar=""
    local skip_pkg="${FORGE_SKIP_PKG:-0}"

    while [[ $# -gt 0 ]]; do
        case "$1" in
            --tag) openemr_tag="$2"; shift 2 ;;
            --php) php_input="$2"; shift 2 ;;
            --arch) arch="$2"; shift 2 ;;
            --output-dir) output_dir="$2"; shift 2 ;;
            --work-dir) work_dir="$2"; shift 2 ;;
            --phar) existing_phar="$2"; shift 2 ;;
            --skip-pkg) skip_pkg="1"; shift ;;
            *) forge_log_error "Unknown option for build_freebsd_guest.sh: $1"; return 1 ;;
        esac
    done

    local norm_arch repo_root
    norm_arch="$(forge_normalize_arch "${arch:-$(uname -m)}")"
    repo_root="$(forge_repo_root)"
    output_dir="${output_dir:-${repo_root}/freebsd/dist}"
    work_dir="${work_dir:-/tmp/forge-freebsd-build}"
    mkdir -p "${output_dir}" "${work_dir}"
    output_dir="$(cd "${output_dir}" && pwd)"
    work_dir="$(cd "${work_dir}" && pwd)"
    if [[ -n "${existing_phar}" && -f "${existing_phar}" ]]; then
        existing_phar="$(cd "$(dirname "${existing_phar}")" && pwd)/$(basename "${existing_phar}")"
    fi

    local need_staging="1"
    if [[ -n "${existing_phar}" && -f "${existing_phar}" ]]; then
        need_staging="0"
    fi

    if [[ "${skip_pkg}" != "1" ]]; then
        forge_install_freebsd_packages "${need_staging}"
    fi

    local php_patch
    php_patch="$(forge_resolve_php_patch_version "${php_input}")"
    local php_tarball="${work_dir}/php-${php_patch}.tar.xz"
    local php_src_dir="${work_dir}/php-src"
    local php_install_dir="${work_dir}/php-install"
    local curl_bin="${FORGE_CURL_BIN:-curl}"
    local gmake_bin="${FORGE_GMAKE_BIN:-gmake}"
    local jobs
    jobs="$(forge_parallel_jobs)"

    local php_dl_cmd=("${curl_bin}" -fsSL -o "${php_tarball}" "${FORGE_PHP_DIST_URL:-https://www.php.net/distributions}/php-${php_patch}.tar.xz")
    forge_retry 3 "${FORGE_RETRY_DELAY:-5}" "${php_dl_cmd[@]}"
    rm -rf "${php_src_dir}" "${php_install_dir}"
    mkdir -p "${php_src_dir}" "${php_install_dir}"
    tar -xf "${php_tarball}" -C "${php_src_dir}" --strip-components=1

    local extra_cfg_flags=()
    if [[ "${FORGE_SKIP_PECL:-0}" != "1" ]]; then
        local imagick_url="${FORGE_IMAGICK_TARBALL_URL:-https://github.com/Imagick/imagick/archive/${FORGE_DEFAULT_IMAGICK_REF}.tar.gz}"
        local phpredis_url="${FORGE_PHPREDIS_TARBALL_URL:-https://github.com/phpredis/phpredis/archive/${FORGE_DEFAULT_PHPREDIS_REF}.tar.gz}"
        forge_stage_pecl_extension "redis" "${php_src_dir}" "${work_dir}" "${phpredis_url}"
        forge_stage_pecl_extension "imagick" "${php_src_dir}" "${work_dir}" "${imagick_url}"
        extra_cfg_flags+=(--enable-redis --with-imagick=/usr/local)
    fi

    local prev_pwd="${PWD}"
    cd "${php_src_dir}"
    ./buildconf --force
    export PKG_CONFIG_PATH="/usr/local/libdata/pkgconfig:/usr/local/lib/pkgconfig:${PKG_CONFIG_PATH:-}"
    export CFLAGS="-O2 -I/usr/local/include"
    export CPPFLAGS="-I/usr/local/include"
    export LDFLAGS="-L/usr/local/lib -Wl,-rpath,/usr/local/lib"
    export LIBS="-lm -lpthread -lstdc++ -lintl -liconv -lz"

    local cfg_cmd=(./configure "--prefix=${php_install_dir}" --enable-cli --enable-cgi --enable-fpm --enable-bcmath --enable-calendar --enable-exif --enable-ftp --enable-gd --with-freetype --with-jpeg --with-webp --enable-intl --with-ldap=/usr/local --enable-mbstring --enable-mysqlnd --enable-opcache --enable-pcntl --enable-pdo --enable-soap --enable-sockets --with-gettext=/usr/local --with-mhash --with-mysqli=mysqlnd --with-openssl=/usr/local --with-pdo-mysql=mysqlnd --with-iconv=/usr/local --with-sodium=/usr/local --with-xsl=/usr/local --with-zip --with-zlib --with-curl --enable-phar ${extra_cfg_flags[@]+"${extra_cfg_flags[@]}"})
    "${cfg_cmd[@]}"
    "${gmake_bin}" "-j${jobs}"
    "${gmake_bin}" install
    cd "${prev_pwd}"

    local built_php_cli="${php_install_dir}/bin/php"
    local phar_file="${work_dir}/openemr-${openemr_tag}.phar"
    if [[ "${need_staging}" == "0" ]]; then
        if [[ "${existing_phar}" != "${phar_file}" ]]; then
            cp -f "${existing_phar}" "${phar_file}"
        fi
    else
        local composer_cmd_bin
        composer_cmd_bin="$(forge_ensure_composer_phar "${work_dir}" "${built_php_cli}")"
        FORGE_PHP_BIN="${built_php_cli}" FORGE_COMPOSER_BIN="${composer_cmd_bin}" forge_stage_and_build_phar "${openemr_tag}" "${phar_file}" "${work_dir}/stage"
    fi

    local dist_name="openemr-${openemr_tag}-freebsd-${norm_arch}"
    local dist_dir="${work_dir}/${dist_name}"
    rm -rf "${dist_dir}"
    mkdir -p "${dist_dir}/bin" "${dist_dir}/lib"

    cp -f "${built_php_cli}" "${dist_dir}/bin/php"
    cp -f "${php_install_dir}/bin/php-cgi" "${dist_dir}/bin/php-cgi"
    cp -f "${php_install_dir}/sbin/php-fpm" "${dist_dir}/bin/php-fpm"
    chmod +x "${dist_dir}/bin/php" "${dist_dir}/bin/php-cgi" "${dist_dir}/bin/php-fpm"
    cp -f "${phar_file}" "${dist_dir}/openemr.phar"
    cp -f "${repo_root}/config/freebsd-launcher.txt" "${dist_dir}/openemr"
    chmod +x "${dist_dir}/openemr"

    forge_bundle_freebsd_libs "${dist_dir}"

    tar -czf "${output_dir}/${dist_name}.tar.gz" -C "${work_dir}" "${dist_name}"
    cp -f "${phar_file}" "${output_dir}/openemr-${openemr_tag}.phar"
    cp -f "${dist_dir}/bin/php" "${output_dir}/php-cli-${openemr_tag}-freebsd-${norm_arch}"
    cp -f "${dist_dir}/bin/php-cgi" "${output_dir}/php-cgi-${openemr_tag}-freebsd-${norm_arch}"
    cp -f "${dist_dir}/bin/php-fpm" "${output_dir}/php-fpm-${openemr_tag}-freebsd-${norm_arch}"
    chmod +x "${output_dir}/php-cli-${openemr_tag}-freebsd-${norm_arch}" "${output_dir}/php-cgi-${openemr_tag}-freebsd-${norm_arch}" "${output_dir}/php-fpm-${openemr_tag}-freebsd-${norm_arch}"

    if [[ "${FORGE_SKIP_VERIFY:-0}" != "1" ]]; then
        forge_verify_built_sapis "${output_dir}" "freebsd" "${norm_arch}" "${openemr_tag}" "${php_patch}" "${dist_dir}/lib"
    fi

    forge_log_ok "FreeBSD ${norm_arch} distribution packaged in ${output_dir}"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    forge_build_freebsd_native "$@"
fi
