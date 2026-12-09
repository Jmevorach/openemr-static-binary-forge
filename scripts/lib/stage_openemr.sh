#!/usr/bin/env bash
# Stage OpenEMR source tree, install production dependencies, compile frontend assets, and build PHAR

set -euo pipefail

# shellcheck source=scripts/lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/common.sh"

forge_stage_and_build_phar() {
    local openemr_tag="$1"
    local output_phar="$2"
    local work_dir="${3:-$(mktemp -d "${TMPDIR:-/tmp}/forge-stage.XXXXXX")}"

    local git_bin="${FORGE_GIT_BIN:-git}"
    local composer_bin="${FORGE_COMPOSER_BIN:-composer}"
    local npm_bin="${FORGE_NPM_BIN:-npm}"
    local npx_bin="${FORGE_NPX_BIN:-npx}"
    local node_bin="${FORGE_NODE_BIN:-node}"
    local php_bin="${FORGE_PHP_BIN:-php}"
    local repo_url="${FORGE_OPENEMR_GIT_URL:-https://github.com/openemr/openemr.git}"
    local repo_root
    repo_root="$(forge_repo_root)"

    local src_dir="${work_dir}/openemr-source"
    local stage_dir="${work_dir}/openemr-phar"
    local tag_marker="${work_dir}/openemr-phar.tag"

    if [[ "$(cat "${tag_marker}" 2>/dev/null || true)" == "${openemr_tag}" ]] && [[ -f "${stage_dir}/vendor/autoload.php" ]] && [[ -f "${stage_dir}/oauth2/authorize.php" ]] && [[ -f "${stage_dir}/public/themes/style_light.css" ]]; then
        forge_log_ok "Reusing verified staged OpenEMR ${openemr_tag} tree at ${stage_dir}"
    else
        rm -rf "${src_dir}" "${stage_dir}" "${tag_marker}"
        mkdir -p "${work_dir}"
        forge_log_info "Cloning OpenEMR ${openemr_tag}..."
        local clone_cmd=("${git_bin}" clone --depth 1 --branch "${openemr_tag}" "${repo_url}" "${src_dir}")
        forge_retry 3 "${FORGE_RETRY_DELAY:-2}" "${clone_cmd[@]}"

        mkdir -p "${stage_dir}"
        (cd "${src_dir}" && "${git_bin}" archive HEAD | tar -x -C "${stage_dir}")
        rm -rf "${stage_dir}/.git" "${stage_dir}/tests" "${stage_dir}/.github" "${stage_dir}/docs"

        local mem_limit ram_gb
        mem_limit="$(forge_composer_memory_limit)"
        ram_gb="$(forge_detect_ram_gb)"

        forge_log_info "Installing OpenEMR Composer production dependencies (memory=${mem_limit})..."
        local composer_cmd=(env "COMPOSER_MEMORY_LIMIT=${mem_limit}" "COMPOSER_PROCESS_TIMEOUT=0" "${composer_bin}" install --working-dir "${stage_dir}" --ignore-platform-reqs --no-dev --optimize-autoloader --prefer-dist --no-interaction)
        forge_retry 3 "${FORGE_RETRY_DELAY:-5}" "${composer_cmd[@]}"

        if [[ -f "${stage_dir}/package.json" ]]; then
            forge_log_info "Building OpenEMR frontend assets..."
            export npm_config_yes=true
            export CI=true
            export NODE_OPTIONS="--max-old-space-size=$(( ram_gb * 512 ))"

            (cd "${stage_dir}" && "${npm_bin}" install -g --yes napa gulp-cli) || forge_log_warn "Global napa/gulp-cli install returned non-zero; continuing with local npx"
            if ! (cd "${stage_dir}" && "${npm_bin}" ci); then
                forge_log_warn "npm ci failed; falling back to npm install"
                (cd "${stage_dir}" && "${npm_bin}" install)
            fi

            if [[ ! -d "${stage_dir}/public/assets/bootstrap-rtl/scss" && -f "${stage_dir}/scripts/install-assets.js" ]]; then
                forge_log_warn "bootstrap-rtl missing after npm install; retrying napa asset install"
                (cd "${stage_dir}" && "${npx_bin}" napa && "${node_bin}" scripts/install-assets.js)
            fi

            (cd "${stage_dir}" && "${npm_bin}" run build)
        fi

        printf "%s\n" "${openemr_tag}" > "${tag_marker}"
    fi

    forge_log_info "Building and verifying PHAR archive ${output_phar}..."
    "${php_bin}" -d memory_limit=2048M -d phar.readonly=0 "${repo_root}/bin/forge.php" build-phar --source "${stage_dir}" --output "${output_phar}" --tag "${openemr_tag}"
    "${php_bin}" -d memory_limit=2048M -d phar.readonly=0 "${repo_root}/bin/forge.php" verify-phar --phar "${output_phar}" --tag "${openemr_tag}"
}

forge_stage_openemr_cli() {
    local tag="${OPENEMR_VERSION:-v8_6_0}"
    local output=""
    local work_dir=""
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --tag) tag="$2"; shift 2 ;;
            --output) output="$2"; shift 2 ;;
            --work-dir) work_dir="$2"; shift 2 ;;
            *) forge_log_error "Unknown option for stage_openemr.sh: $1"; return 1 ;;
        esac
    done
    if [[ -z "${output}" ]]; then
        forge_log_error "Missing required --output <path.phar>"
        return 1
    fi
    forge_stage_and_build_phar "${tag}" "${output}" "${work_dir}"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    forge_stage_openemr_cli "$@"
fi
