#!/usr/bin/env bash
# Shared BATS helper functions and stub builders

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
export REPO_ROOT

setup_fixture_env() {
    FIXTURE_DIR="$(mktemp -d "${BATS_TEST_TMPDIR:-/tmp}/forge-bats.XXXXXX")"
    STUB_BIN_DIR="${FIXTURE_DIR}/bin"
    ARTIFACT_DIR="${FIXTURE_DIR}/artifacts"
    mkdir -p "${STUB_BIN_DIR}" "${ARTIFACT_DIR}"
    export FIXTURE_DIR STUB_BIN_DIR ARTIFACT_DIR
    export PATH="${STUB_BIN_DIR}:${PATH}"
    export FORGE_NO_EXEC=1
    export FORGE_RETRY_DELAY=0
    export FORGE_NO_FALLBACK_SEARCH=1
}

teardown_fixture_env() {
    if [[ -n "${FIXTURE_DIR:-}" && -d "${FIXTURE_DIR}" ]]; then
        rm -rf "${FIXTURE_DIR}"
    fi
}

create_valid_openemr_phar() {
    local out_phar="$1"
    local tag="${2:-v8_6_0}"
    local ver_body="${tag#v}"
    local major minor patch
    IFS='_' read -r major minor patch <<< "${ver_body}"

    local stage="${FIXTURE_DIR}/phar-src-${tag}"
    mkdir -p "${stage}/vendor" "${stage}/oauth2" "${stage}/public/themes" "${stage}/interface/main"
    printf "<?php\n\$v_major='%s';\n\$v_minor='%s';\n\$v_patch='%s';\n" "${major}" "${minor}" "${patch}" > "${stage}/version.php"
    printf "<?php\n" > "${stage}/vendor/autoload.php"
    printf "<?php\n" > "${stage}/oauth2/authorize.php"
    printf "body {}\n" > "${stage}/public/themes/style_light.css"
    printf "<?php\n" > "${stage}/interface/main/main_screen.php"

    php -d phar.readonly=0 "${REPO_ROOT}/bin/forge.php" build-phar --source "${stage}" --output "${out_phar}" --tag "${tag}" >/dev/null
}

create_stub_php_sapis() {
    local target_dir="$1"
    local platform_os="$2"
    local arch="$3"
    local tag="${4:-v8_6_0}"
    local php_ver="${5:-8.5.13}"

    mkdir -p "${target_dir}"
    local real_php
    real_php="$(command -v php)"

    cat > "${target_dir}/php-cli-${tag}-${platform_os}-${arch}" <<EOF
#!/usr/bin/env bash
if [[ "\${1:-}" == "-v" || "\${1:-}" == "--version" ]]; then
    echo "PHP ${php_ver} (cli) (built: Dec 9 2026)"
    exit 0
fi
if [[ "\${1:-}" == "-m" ]]; then
    printf "bcmath\ncurl\nintl\nmbstring\nmysqli\nopenssl\npcntl\npdo_mysql\nphar\nsoap\nsockets\nzip\n"
    exit 0
fi
for arg in "\$@"; do
    if [[ "\${arg}" == "-S" ]]; then
        echo "MOCK_BUILTIN_SERVER \$*"
        exit 0
    fi
    if [[ "\${arg}" == "echo PHP_VERSION;" ]]; then
        printf "%s" "${php_ver}"
        exit 0
    fi
done
exec "${real_php}" "\$@"
EOF

    cat > "${target_dir}/php-cgi-${tag}-${platform_os}-${arch}" <<EOF
#!/usr/bin/env bash
if [[ "\${1:-}" == "-v" || "\${1:-}" == "--version" ]]; then
    echo "PHP ${php_ver} (cgi-fcgi)"
    exit 0
fi
echo "MOCK_CGI_EXEC \$*"
EOF

    cat > "${target_dir}/php-fpm-${tag}-${platform_os}-${arch}" <<EOF
#!/usr/bin/env bash
if [[ "\${1:-}" == "-v" || "\${1:-}" == "--version" ]]; then
    echo "PHP ${php_ver} (fpm-fcgi)"
    exit 0
fi
echo "MOCK_FPM_EXEC \$*"
EOF

    cat > "${target_dir}/openemr-${tag}-${platform_os}-${arch}" <<EOF
#!/usr/bin/env bash
echo "MOCK_MICRO_BINARY"
EOF

    chmod +x "${target_dir}/php-cli-${tag}-${platform_os}-${arch}" \
        "${target_dir}/php-cgi-${tag}-${platform_os}-${arch}" \
        "${target_dir}/php-fpm-${tag}-${platform_os}-${arch}" \
        "${target_dir}/openemr-${tag}-${platform_os}-${arch}"
}
