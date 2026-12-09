#!/usr/bin/env bash
# Unified Static PHP CLI (SPC) builder for macOS and Linux (amd64 & arm64)

set -euo pipefail

# shellcheck source=scripts/lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/common.sh"
# shellcheck source=scripts/lib/artifacts.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/artifacts.sh"
# shellcheck source=scripts/lib/stage_openemr.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/stage_openemr.sh"

FORGE_DEFAULT_EXTENSIONS="bcmath,exif,gd,intl,ldap,mbstring,mysqli,opcache,openssl,pcntl,pdo_mysql,phar,redis,soap,sockets,zip,imagick,filter,curl,dom,fileinfo,simplexml,xmlreader,xmlwriter,xsl,ctype,calendar,tokenizer,iconv,sodium"

forge_install_musl_ar_wrapper() {
    local spc_arch="$1"
    local musl_bin_dir="${FORGE_MUSL_BIN_DIR:-/usr/local/musl/bin}"
    local ar_path="${musl_bin_dir}/${spc_arch}-linux-musl-ar"
    if [[ -x "${ar_path}" && ! -e "${ar_path}.real" ]]; then
        local repo_root
        repo_root="$(forge_repo_root)"
        mv "${ar_path}" "${ar_path}.real"
        forge_render_template "${repo_root}/config/musl-ar-wrapper.txt" "${ar_path}" "__MUSL_BIN_DIR__" "${musl_bin_dir}" "__MUSL_ARCH__" "${spc_arch}"
        chmod +x "${ar_path}"
        forge_log_info "Installed resilient musl ar wrapper at ${ar_path}"
    fi
}

forge_resolve_libtiff_url() {
    if [[ -n "${FORGE_LIBTIFF_TARBALL_URL:-}" ]]; then
        printf "%s\n" "${FORGE_LIBTIFF_TARBALL_URL}"
        return 0
    fi
    local tiff_ver="${FORGE_DEFAULT_LIBTIFF_TAG#v}"
    local primary="https://download.osgeo.org/libtiff/tiff-${tiff_ver}.tar.gz"
    local fallback="https://fossies.org/linux/misc/tiff-${tiff_ver}.tar.gz"
    local curl_bin="${FORGE_CURL_BIN:-curl}"
    if "${curl_bin}" -fsSIL --max-time 5 "${primary}" >/dev/null 2>&1; then
        printf "%s\n" "${primary}"
        return 0
    fi
    printf "%s\n" "${fallback}"
}

forge_ensure_spc_binary() {
    local platform_os="$1"
    local spc_arch="$2"
    local work_dir="$3"
    local spc_tag="$4"
    local spc_repo="$5"

    if [[ -n "${FORGE_SPC_BIN:-}" && -x "${FORGE_SPC_BIN}" ]]; then
        printf "%s\n" "${FORGE_SPC_BIN}"
        return 0
    fi

    local spc_bin="${work_dir}/spc"
    if [[ -x "${spc_bin}" ]]; then
        printf "%s\n" "${spc_bin}"
        return 0
    fi

    local curl_bin="${FORGE_CURL_BIN:-curl}"
    local archive="${work_dir}/spc-${platform_os}-${spc_arch}.tar.gz"
    local url="https://github.com/${spc_repo}/releases/download/${spc_tag}/spc-${platform_os}-${spc_arch}.tar.gz"
    mkdir -p "${work_dir}"
    local dl_cmd=("${curl_bin}" -fsSL -o "${archive}" "${url}")
    forge_retry 3 "${FORGE_RETRY_DELAY:-3}" "${dl_cmd[@]}"
    tar -xzf "${archive}" -C "${work_dir}"
    chmod +x "${spc_bin}"
    printf "%s\n" "${spc_bin}"
}

forge_build_spc_in_docker() {
    local arch="$1"
    local openemr_tag="$2"
    local php_version="$3"
    local spc_tag="$4"
    local spc_repo="$5"
    local extensions="$6"
    local output_dir="$7"
    local existing_phar="$8"

    local docker_bin="${FORGE_DOCKER_BIN:-docker}"
    local base_image="${DOCKER_BASE_IMAGE:-ubuntu:26.04}"
    local image_tag="openemr-builder-${arch}:latest"
    local repo_root
    repo_root="$(forge_repo_root)"

    if ! "${docker_bin}" info >/dev/null 2>&1; then
        forge_log_error "Docker daemon is not running"
        return 1
    fi

    if [[ "${FORGE_REUSE_BUILDER_IMAGE:-1}" != "1" ]] || ! "${docker_bin}" image inspect "${image_tag}" >/dev/null 2>&1; then
        forge_log_info "Building Linux (${arch}) builder image ${image_tag}..."
        local build_cmd=("${docker_bin}" build --platform "linux/${arch}" --build-arg "DOCKER_BASE_IMAGE=${base_image}" -t "${image_tag}" -f "${repo_root}/config/Dockerfile.linux-builder" "${repo_root}/config")
        "${build_cmd[@]}"
    fi

    local spc_cache_dir="${output_dir}/.spc-workdir"
    mkdir -p "${spc_cache_dir}/musl" "${output_dir}"

    if [[ -z "${GITHUB_TOKEN:-}" ]] && command -v gh >/dev/null 2>&1; then
        GITHUB_TOKEN="$(gh auth token 2>/dev/null || true)"
        export GITHUB_TOKEN
    fi

    local run_cmd=("${docker_bin}" run --rm --platform "linux/${arch}" -v "${repo_root}:/workspace" -v "${output_dir}:/output" -v "${spc_cache_dir}:/spc-work" -v "${spc_cache_dir}/musl:/usr/local/musl")
    if [[ -n "${GITHUB_TOKEN:-}" ]]; then
        run_cmd+=(-e "GITHUB_TOKEN=${GITHUB_TOKEN}")
    fi

    local inner_args=(bash /workspace/scripts/lib/build_spc.sh --os linux --arch "${arch}" --tag "${openemr_tag}" --php "${php_version}" --spc-tag "${spc_tag}" --spc-repo "${spc_repo}" --extensions "${extensions}" --output-dir /output --work-dir /spc-work --no-docker)
    if [[ -n "${existing_phar}" && -f "${existing_phar}" ]]; then
        cp -f "${existing_phar}" "${output_dir}/input-openemr.phar"
        inner_args+=(--phar /output/input-openemr.phar)
    fi

    "${run_cmd[@]}" "${image_tag}" "${inner_args[@]}"
    rm -f "${output_dir}/input-openemr.phar"
}

forge_build_spc_native() {
    local platform_os="$1"
    local arch="$2"
    local openemr_tag="$3"
    local php_version="$4"
    local spc_tag="$5"
    local spc_repo="$6"
    local extensions="$7"
    local output_dir="$8"
    local work_dir="$9"
    local existing_phar="${10:-}"
    local copy_to_root="${11:-0}"

    local norm_arch spc_arch repo_root jobs
    norm_arch="$(forge_normalize_arch "${arch}")"
    spc_arch="$(forge_spc_arch "${norm_arch}")"
    repo_root="$(forge_repo_root)"
    jobs="$(forge_parallel_jobs)"

    mkdir -p "${work_dir}" "${output_dir}"
    work_dir="$(cd "${work_dir}" && pwd)"
    output_dir="$(cd "${output_dir}" && pwd)"
    if [[ -n "${existing_phar}" && -f "${existing_phar}" ]]; then
        existing_phar="$(cd "$(dirname "${existing_phar}")" && pwd)/$(basename "${existing_phar}")"
    fi

    local phar_source="${work_dir}/openemr-${openemr_tag}.phar"
    if [[ -n "${existing_phar}" && -f "${existing_phar}" ]]; then
        if [[ "${existing_phar}" != "${phar_source}" ]]; then
            cp -f "${existing_phar}" "${phar_source}"
        fi
        "${FORGE_PHP_BIN:-php}" -d memory_limit=2048M -d phar.readonly=0 "${repo_root}/bin/forge.php" verify-phar --phar "${phar_source}" --tag "${openemr_tag}"
    else
        forge_stage_and_build_phar "${openemr_tag}" "${phar_source}" "${work_dir}/stage"
    fi

    local spc_bin
    spc_bin="$(forge_ensure_spc_binary "${platform_os}" "${spc_arch}" "${work_dir}" "${spc_tag}" "${spc_repo}")"

    if [[ "${platform_os}" == "linux" ]]; then
        rm -rf "${work_dir}/source/musl-"*
    fi

    local prev_pwd="${PWD}"
    cd "${work_dir}"
    "${spc_bin}" doctor --auto-fix || forge_log_warn "spc doctor reported warnings; continuing"
    if [[ "${platform_os}" == "linux" ]]; then
        forge_install_musl_ar_wrapper "${spc_arch}"
    fi

    local dl_cmd=("${spc_bin}" download --with-php="${php_version}" --for-extensions="${extensions}" --retry 5)
    if [[ "${spc_tag}" == 3.* ]]; then
        local libtiff_url imagick_url phpredis_url
        libtiff_url="$(forge_resolve_libtiff_url)"
        imagick_url="${FORGE_IMAGICK_TARBALL_URL:-https://github.com/Imagick/imagick/archive/${FORGE_DEFAULT_IMAGICK_REF}.tar.gz}"
        phpredis_url="${FORGE_PHPREDIS_TARBALL_URL:-https://github.com/phpredis/phpredis/archive/${FORGE_DEFAULT_PHPREDIS_REF}.tar.gz}"
        dl_cmd+=(--without-suggests --custom-url "libtiff:${libtiff_url}" --custom-url "ext-imagick:${imagick_url}" --custom-url "ext-redis:${phpredis_url}")
    fi
    forge_retry 3 "${FORGE_RETRY_DELAY:-15}" "${dl_cmd[@]}"

    export MAKEFLAGS="-j${jobs}"
    export MAKE_JOBS="${jobs}"
    export NPROC="${jobs}"

    if ! "${spc_bin}" build --build-cli --build-cgi --build-fpm --build-micro "${extensions}"; then
        forge_log_warn "Parallel SPC build failed; retrying single-threaded..."
        export SPC_CONCURRENCY=1
        export MAKEFLAGS="-j1"
        export MAKE_JOBS="1"
        "${spc_bin}" build --build-cli --build-cgi --build-fpm --build-micro "${extensions}"
    fi

    local final_bin="${output_dir}/openemr-${openemr_tag}-${platform_os}-${norm_arch}"
    "${spc_bin}" micro:combine "${phar_source}" -O "${final_bin}"
    chmod +x "${final_bin}"
    cd "${prev_pwd}"

    cp -f "${work_dir}/buildroot/bin/php" "${output_dir}/php-cli-${openemr_tag}-${platform_os}-${norm_arch}"
    cp -f "${work_dir}/buildroot/bin/php-cgi" "${output_dir}/php-cgi-${openemr_tag}-${platform_os}-${norm_arch}"
    cp -f "${work_dir}/buildroot/bin/php-fpm" "${output_dir}/php-fpm-${openemr_tag}-${platform_os}-${norm_arch}"
    chmod +x "${output_dir}/php-cli-${openemr_tag}-${platform_os}-${norm_arch}" "${output_dir}/php-cgi-${openemr_tag}-${platform_os}-${norm_arch}" "${output_dir}/php-fpm-${openemr_tag}-${platform_os}-${norm_arch}"

    cp -f "${phar_source}" "${output_dir}/openemr-${openemr_tag}.phar"
    if [[ "${platform_os}" == "linux" ]]; then
        cp -f "${phar_source}" "${output_dir}/openemr.phar"
    fi

    if [[ "${FORGE_SKIP_VERIFY:-0}" != "1" ]]; then
        local php_prefix="${php_version}"
        forge_verify_built_sapis "${output_dir}" "${platform_os}" "${norm_arch}" "${openemr_tag}" "${php_prefix}"
    fi

    local copy_root_dir="${FORGE_COPY_ROOT_DIR:-${repo_root}}"
    if [[ "${copy_to_root}" == "1" && "${output_dir}" != "${copy_root_dir}" ]]; then
        for artifact in "openemr-${openemr_tag}-${platform_os}-${norm_arch}" "php-cli-${openemr_tag}-${platform_os}-${norm_arch}" "php-cgi-${openemr_tag}-${platform_os}-${norm_arch}" "php-fpm-${openemr_tag}-${platform_os}-${norm_arch}" "openemr-${openemr_tag}.phar"; do
            cp -f "${output_dir}/${artifact}" "${copy_root_dir}/${artifact}"
        done
    fi

    forge_log_ok "Build complete for ${platform_os}/${norm_arch} -> ${output_dir}"
}

forge_build_spc_cli() {
    local platform_os=""
    local arch=""
    local openemr_tag="${OPENEMR_VERSION:-v8_6_0}"
    local php_version="${PHP_VERSION:-8.6}"
    local spc_tag="${STATIC_PHP_CLI_RELEASE_TAG:-3.0.0}"
    local spc_repo="${STATIC_PHP_CLI_REPO:-crazywhalecc/static-php-cli}"
    spc_repo="${spc_repo#https://github.com/}"
    spc_repo="${spc_repo%.git}"
    local extensions="${PHP_EXTENSIONS:-${FORGE_DEFAULT_EXTENSIONS}}"
    local output_dir=""
    local work_dir=""
    local existing_phar=""
    local use_docker="${FORGE_LINUX_DOCKER:-0}"
    local copy_to_root="0"

    while [[ $# -gt 0 ]]; do
        case "$1" in
            --os) platform_os="$2"; shift 2 ;;
            --arch) arch="$2"; shift 2 ;;
            --tag) openemr_tag="$2"; shift 2 ;;
            --php) php_version="$2"; shift 2 ;;
            --spc-tag) spc_tag="$2"; shift 2 ;;
            --spc-repo) spc_repo="$2"; shift 2 ;;
            --extensions) extensions="$2"; shift 2 ;;
            --output-dir) output_dir="$2"; shift 2 ;;
            --work-dir) work_dir="$2"; shift 2 ;;
            --phar) existing_phar="$2"; shift 2 ;;
            --docker) use_docker="1"; shift ;;
            --no-docker) use_docker="0"; shift ;;
            --copy-to-root) copy_to_root="1"; shift ;;
            --debug) shift ;;
            v[0-9]*|[0-9]*_*_*) openemr_tag="$1"; shift ;;
            *) forge_log_error "Unknown argument for build_spc.sh: $1"; return 1 ;;
        esac
    done

    if [[ -n "${FORGE_OUTPUT_DIR_OVERRIDE:-}" ]]; then
        output_dir="${FORGE_OUTPUT_DIR_OVERRIDE}"
    fi
    local copy_root_dir="${FORGE_COPY_ROOT_DIR:-$(forge_repo_root)}"

    if [[ -z "${platform_os}" || -z "${arch}" || -z "${output_dir}" ]]; then
        forge_log_error "Usage: build_spc.sh --os <macos|linux> --arch <amd64|arm64> --output-dir <dir> [options]"
        return 1
    fi

    if [[ "${platform_os}" == "linux" && "${use_docker}" == "1" ]]; then
        forge_build_spc_in_docker "${arch}" "${openemr_tag}" "${php_version}" "${spc_tag}" "${spc_repo}" "${extensions}" "${output_dir}" "${existing_phar}"
        if [[ "${copy_to_root}" == "1" ]]; then
            local norm_arch
            norm_arch="$(forge_normalize_arch "${arch}")"
            for artifact in "openemr-${openemr_tag}-linux-${norm_arch}" "php-cli-${openemr_tag}-linux-${norm_arch}" "php-cgi-${openemr_tag}-linux-${norm_arch}" "php-fpm-${openemr_tag}-linux-${norm_arch}" "openemr-${openemr_tag}.phar"; do
                cp -f "${output_dir}/${artifact}" "${copy_root_dir}/${artifact}"
            done
        fi
        return 0
    fi

    if [[ -z "${work_dir}" ]]; then
        work_dir="${output_dir}/build-tmp"
    fi
    forge_build_spc_native "${platform_os}" "${arch}" "${openemr_tag}" "${php_version}" "${spc_tag}" "${spc_repo}" "${extensions}" "${output_dir}" "${work_dir}" "${existing_phar}" "${copy_to_root}"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    forge_build_spc_cli "$@"
fi
