#!/usr/bin/env bats

load test_helper

setup() {
    setup_fixture_env
}

teardown() {
    teardown_fixture_env
}

@test "stage_openemr.sh stages, retries npm/napa, builds PHAR, and reuses matching tag cache" {
    # Create a tiny local git repo pretending to be openemr/openemr with tag v8_6_0
    local origin_repo="${FIXTURE_DIR}/openemr-origin"
    mkdir -p "${origin_repo}/vendor" "${origin_repo}/oauth2" "${origin_repo}/interface/main" "${origin_repo}/scripts"
    printf "<?php\n\$v_major='8';\n\$v_minor='6';\n\$v_patch='0';\n" > "${origin_repo}/version.php"
    printf "<?php\n" > "${origin_repo}/vendor/autoload.php"
    printf "<?php\n" > "${origin_repo}/oauth2/authorize.php"
    printf "<?php\n" > "${origin_repo}/interface/main/main_screen.php"
    printf '{"name":"openemr/openemr"}\n' > "${origin_repo}/composer.json"
    printf '{"scripts":{"build":"echo built"}}\n' > "${origin_repo}/package.json"
    printf "// install-assets\n" > "${origin_repo}/scripts/install-assets.js"

    git -C "${origin_repo}" init -q
    git -C "${origin_repo}" config user.email "test@example.com"
    git -C "${origin_repo}" config user.name "Test"
    git -C "${origin_repo}" add -A
    git -C "${origin_repo}" commit -qm "init"
    git -C "${origin_repo}" tag v8_6_0

    cat > "${STUB_BIN_DIR}/composer" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    cat > "${STUB_BIN_DIR}/npm" <<'EOF'
#!/usr/bin/env bash
if [[ "$1" == "install" && "$2" == "-g" ]]; then exit 1; fi
if [[ "$1" == "ci" ]]; then exit 1; fi
if [[ "$1" == "install" ]]; then exit 0; fi
if [[ "$1" == "run" && "$2" == "build" ]]; then
    mkdir -p public/themes
    printf "body {}\n" > public/themes/style_light.css
    exit 0
fi
exit 0
EOF
    cat > "${STUB_BIN_DIR}/npx" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    cat > "${STUB_BIN_DIR}/node" <<'EOF'
#!/usr/bin/env bash
mkdir -p public/assets/bootstrap-rtl/scss
exit 0
EOF
    chmod +x "${STUB_BIN_DIR}/composer" "${STUB_BIN_DIR}/npm" "${STUB_BIN_DIR}/npx" "${STUB_BIN_DIR}/node"

    export FORGE_OPENEMR_GIT_URL="${origin_repo}"
    local out_phar="${FIXTURE_DIR}/out/openemr-v8_6_0.phar"
    local work="${FIXTURE_DIR}/stage-work"

    # Error CLI branches
    run "${REPO_ROOT}/scripts/lib/stage_openemr.sh" --bad-flag
    [ "$status" -eq 1 ]
    run "${REPO_ROOT}/scripts/lib/stage_openemr.sh" --tag v8_6_0
    [ "$status" -eq 1 ]

    # First run clones and builds
    "${REPO_ROOT}/scripts/lib/stage_openemr.sh" --tag v8_6_0 --output "${out_phar}" --work-dir "${work}"
    [ -f "${out_phar}" ]

    # Second run reuses staged tree via openemr-phar.tag
    "${REPO_ROOT}/scripts/lib/stage_openemr.sh" --tag v8_6_0 --output "${out_phar}" --work-dir "${work}"
}

@test "build_spc.sh covers musl ar wrapper, SPC download, native build, single-thread retry, and Docker build" {
    local prebuilt_phar="${FIXTURE_DIR}/prebuilt.phar"
    create_valid_openemr_phar "${prebuilt_phar}" "v8_6_0"

    # Prepare musl bin dir to cover musl ar wrapper installation
    local musl_bin="${FIXTURE_DIR}/musl/bin"
    mkdir -p "${musl_bin}"
    printf "#!/usr/bin/env bash\nexit 0\n" > "${musl_bin}/x86_64-linux-musl-ar"
    chmod +x "${musl_bin}/x86_64-linux-musl-ar"
    export FORGE_MUSL_BIN_DIR="${musl_bin}"

    # Create fake spc tarball served via stub curl
    local spc_pkg_dir="${FIXTURE_DIR}/spc-pkg"
    mkdir -p "${spc_pkg_dir}"
    local fail_once="${FIXTURE_DIR}/spc-build-once"
    cat > "${spc_pkg_dir}/spc" <<EOF
#!/usr/bin/env bash
cmd="\$1"
if [[ "\${cmd}" == "doctor" ]]; then exit 1; fi
if [[ "\${cmd}" == "download" ]]; then exit 0; fi
if [[ "\${cmd}" == "build" ]]; then
    if [[ ! -f "${fail_once}" ]]; then
        touch "${fail_once}"
        exit 1
    fi
    mkdir -p buildroot/bin
    cp "${ARTIFACT_DIR}/php-cli-v8_6_0-linux-amd64" buildroot/bin/php
    cp "${ARTIFACT_DIR}/php-cgi-v8_6_0-linux-amd64" buildroot/bin/php-cgi
    cp "${ARTIFACT_DIR}/php-fpm-v8_6_0-linux-amd64" buildroot/bin/php-fpm
    exit 0
fi
if [[ "\${cmd}" == "micro:combine" ]]; then
    test -d "\$(dirname "\$4")"
    cp "\$2" "\$4"
    chmod +x "\$4"
    exit 0
fi
exit 0
EOF
    chmod +x "${spc_pkg_dir}/spc"
    create_stub_php_sapis "${ARTIFACT_DIR}" linux amd64 v8_6_0 8.5.13
    tar -czf "${FIXTURE_DIR}/spc.tar.gz" -C "${spc_pkg_dir}" spc

    cat > "${STUB_BIN_DIR}/curl" <<EOF
#!/usr/bin/env bash
while [[ \$# -gt 0 ]]; do
    if [[ "\$1" == "-o" ]]; then cp "${FIXTURE_DIR}/spc.tar.gz" "\$2"; exit 0; fi
    shift
done
exit 0
EOF
    chmod +x "${STUB_BIN_DIR}/curl"

    # CLI error branches
    run "${REPO_ROOT}/scripts/lib/build_spc.sh" --unknown
    [ "$status" -eq 1 ]
    run "${REPO_ROOT}/scripts/lib/build_spc.sh" --os linux
    [ "$status" -eq 1 ]

    # Native Linux build (downloads spc, wraps musl ar, retries build, verifies SAPIs, copies to root)
    local out_linux="${FIXTURE_DIR}/out-linux"
    local root_copy="${FIXTURE_DIR}/root-copy"
    mkdir -p "${root_copy}"
    FORGE_COPY_ROOT_DIR="${root_copy}" "${REPO_ROOT}/scripts/lib/build_spc.sh" --os linux --arch amd64 --tag v8_6_0 --php 8.5 --spc-tag 2.8.5 --spc-repo crazywhalecc/static-php-cli --extensions bcmath,phar --phar "${prebuilt_phar}" --output-dir "${out_linux}" --work-dir "${FIXTURE_DIR}/spc-work" --no-docker --copy-to-root --debug
    [ -f "${out_linux}/openemr.phar" ]
    [ -f "${root_copy}/php-fpm-v8_6_0-linux-amd64" ]
    [ -x "${musl_bin}/x86_64-linux-musl-ar.real" ]

    # Second run exercises cached ${work_dir}/spc binary, relative --output-dir/--phar paths, and FORGE_SPC_BIN override
    FORGE_SKIP_VERIFY=1 "${REPO_ROOT}/scripts/lib/build_spc.sh" --os linux --arch amd64 --tag v8_6_0 --phar "${prebuilt_phar}" --output-dir "${out_linux}" --work-dir "${FIXTURE_DIR}/spc-work" --no-docker
    (cd "${FIXTURE_DIR}" && FORGE_SPC_BIN="${FIXTURE_DIR}/spc-work/spc" FORGE_SKIP_VERIFY=1 "${REPO_ROOT}/scripts/lib/build_spc.sh" --os macos --arch arm64 v8_6_0 --phar "prebuilt.phar" --output-dir "rel-dist/mac_os" --work-dir "${FIXTURE_DIR}/spc-work")

    # Native build without --phar triggers stage_openemr & cover forge_resolve_libtiff_url branches
    source "${REPO_ROOT}/scripts/lib/build_spc.sh"
    [ "$(FORGE_LIBTIFF_TARBALL_URL="https://example.com/tiff.tar.gz" forge_resolve_libtiff_url)" = "https://example.com/tiff.tar.gz" ]
    forge_resolve_libtiff_url | grep -q "osgeo.org"
    FORGE_CURL_BIN="/usr/bin/false" forge_resolve_libtiff_url | grep -q "fossies.org"
    forge_stage_and_build_phar() { cp "${prebuilt_phar}" "$2"; }
    FORGE_SPC_BIN="${FIXTURE_DIR}/spc-work/spc" FORGE_SKIP_VERIFY=1 forge_build_spc_native macos arm64 v8_6_0 8.5 2.8.5 crazywhalecc/static-php-cli bcmath "${FIXTURE_DIR}/out-mac2" "${FIXTURE_DIR}/work-mac2" "" "0"

    # Docker build path: daemon down failure + full success with --docker and --copy-to-root
    cat > "${STUB_BIN_DIR}/docker" <<'EOF'
#!/usr/bin/env bash
if [[ "${MOCK_DOCKER_DOWN:-0}" == "1" && "$1" == "info" ]]; then exit 1; fi
if [[ "$1" == "info" ]]; then exit 0; fi
if [[ "$1" == "image" && "$2" == "inspect" ]]; then exit 1; fi
if [[ "$1" == "build" ]]; then exit 0; fi
if [[ "$1" == "run" ]]; then
    out_dir=""
    for ((i=1; i<=$#; i++)); do
        arg="${!i}"
        if [[ "${arg}" == *":/output" ]]; then out_dir="${arg%:/output}"; fi
    done
    for f in openemr-v8_6_0-linux-amd64 php-cli-v8_6_0-linux-amd64 php-cgi-v8_6_0-linux-amd64 php-fpm-v8_6_0-linux-amd64 openemr-v8_6_0.phar openemr.phar; do
        printf "bin" > "${out_dir}/${f}"
    done
    exit 0
fi
exit 0
EOF
    chmod +x "${STUB_BIN_DIR}/docker"

    run env MOCK_DOCKER_DOWN=1 "${REPO_ROOT}/scripts/lib/build_spc.sh" --os linux --arch amd64 --output-dir "${FIXTURE_DIR}/docker-fail" --docker
    [ "$status" -eq 1 ]

    GITHUB_TOKEN="tok" FORGE_COPY_ROOT_DIR="${root_copy}" "${REPO_ROOT}/scripts/lib/build_spc.sh" --os linux --arch amd64 --tag v8_6_0 --phar "${prebuilt_phar}" --output-dir "${FIXTURE_DIR}/docker-ok" --docker --copy-to-root
    [ -f "${FIXTURE_DIR}/docker-ok/openemr-v8_6_0-linux-amd64" ]
}

@test "build_freebsd_guest.sh covers PHP resolution, pkg install, PECL staging, lib bundling, and packaging" {
    local prebuilt_phar="${FIXTURE_DIR}/fbsd.phar"
    create_valid_openemr_phar "${prebuilt_phar}" "v8_6_0"
    create_stub_php_sapis "${ARTIFACT_DIR}" freebsd amd64 v8_6_0 8.5.13

    # Fake PHP source tarball & PECL extension tarballs
    local fake_php="${FIXTURE_DIR}/php-src-seed"
    mkdir -p "${fake_php}/ext"
    cat > "${fake_php}/buildconf" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    cat > "${fake_php}/configure" <<'EOF'
#!/usr/bin/env bash
for arg in "$@"; do
    case "${arg}" in
        --prefix=*) printf "%s" "${arg#--prefix=}" > .prefix ;;
    esac
done
exit 0
EOF
    chmod +x "${fake_php}/buildconf" "${fake_php}/configure"
    tar -cJf "${FIXTURE_DIR}/php-8.5.13.tar.xz" -C "${FIXTURE_DIR}" php-src-seed

    mkdir -p "${FIXTURE_DIR}/pecl-seed/redis-6.0"
    touch "${FIXTURE_DIR}/pecl-seed/redis-6.0/config.m4"
    tar -czf "${FIXTURE_DIR}/pecl.tgz" -C "${FIXTURE_DIR}/pecl-seed" redis-6.0

    cat > "${STUB_BIN_DIR}/curl" <<EOF
#!/usr/bin/env bash
url="\${!#}"
out=""
while [[ \$# -gt 0 ]]; do
    if [[ "\$1" == "-o" ]]; then out="\$2"; shift 2; continue; fi
    shift
done
if [[ -z "\${out}" ]]; then
    if [[ "\${url}" == *"bad"* ]]; then printf '{}'; exit 0; fi
    printf '{"version":"8.5.13"}'
    exit 0
fi
if [[ "\${out}" == *.tar.xz ]]; then cp "${FIXTURE_DIR}/php-8.5.13.tar.xz" "\${out}"; else cp "${FIXTURE_DIR}/pecl.tgz" "\${out}"; fi
EOF
    cat > "${STUB_BIN_DIR}/pkg" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    cat > "${STUB_BIN_DIR}/gmake" <<EOF
#!/usr/bin/env bash
if [[ "\${1:-}" == "install" ]]; then
    pfx="\$(cat .prefix)"
    mkdir -p "\${pfx}/bin" "\${pfx}/sbin"
    cp "${ARTIFACT_DIR}/php-cli-v8_6_0-freebsd-amd64" "\${pfx}/bin/php"
    cp "${ARTIFACT_DIR}/php-cgi-v8_6_0-freebsd-amd64" "\${pfx}/bin/php-cgi"
    cp "${ARTIFACT_DIR}/php-fpm-v8_6_0-freebsd-amd64" "\${pfx}/sbin/php-fpm"
fi
exit 0
EOF
    # Create a fake /usr/local/lib-style shared lib directory for recursive ldd bundling
    local fake_local="${FIXTURE_DIR}/usr-local"
    mkdir -p "${fake_local}/bin" "${fake_local}/lib"
    printf "#!/bin/sh\n" > "${fake_local}/bin/php83"
    chmod +x "${fake_local}/bin/php83"
    printf "so1" > "${fake_local}/lib/libfake1.so.1"
    printf "so2" > "${fake_local}/lib/libfake2.so.1"
    export FORGE_LOCAL_BIN_DIR="${fake_local}/bin"
    export FORGE_LOCAL_LIB_PREFIX="${fake_local}/"

    cat > "${STUB_BIN_DIR}/ldd" <<EOF
#!/bin/sh
if echo "\$1" | grep -q "libfake1.so.1"; then
    echo "libfake2.so.1 => ${fake_local}/lib/libfake2.so.1 (0x1000)"
else
    echo "libfake1.so.1 => ${fake_local}/lib/libfake1.so.1 (0x1000)"
fi
echo "libc.so.7 => /lib/libc.so.7 (0x2000)"
EOF
    chmod +x "${STUB_BIN_DIR}/curl" "${STUB_BIN_DIR}/pkg" "${STUB_BIN_DIR}/gmake" "${STUB_BIN_DIR}/ldd"

    # CLI error branch & PHP patch resolution branches
    run "${REPO_ROOT}/scripts/lib/build_freebsd_guest.sh" --invalid-opt
    [ "$status" -eq 1 ]

    source "${REPO_ROOT}/scripts/lib/build_freebsd_guest.sh"
    [ "$(forge_resolve_php_patch_version 8.6.0)" = "8.6.0" ]
    [ "$(forge_resolve_php_patch_version 8.5)" = "8.5.13" ]
    run forge_resolve_php_patch_version bad
    [ "$status" -eq 1 ]

    forge_install_freebsd_packages "1"
    forge_install_freebsd_packages "0"

    # Cover both branches of forge_ensure_composer_phar (override vs download)
    FORGE_COMPOSER_BIN="" forge_ensure_composer_phar "${FIXTURE_DIR}/comp-dl" "/bin/echo" >/dev/null
    FORGE_COMPOSER_BIN="/bin/echo" forge_ensure_composer_phar "${FIXTURE_DIR}/comp-dl" "/bin/echo" >/dev/null

    # Full FreeBSD build via CLI with prebuilt PHAR
    local out_fbsd="${FIXTURE_DIR}/out-fbsd"
    "${REPO_ROOT}/scripts/lib/build_freebsd_guest.sh" --tag v8_6_0 --php 8.5 --arch amd64 --phar "${prebuilt_phar}" --output-dir "${out_fbsd}" --work-dir "${FIXTURE_DIR}/fbsd-work"
    [ -f "${out_fbsd}/openemr-v8_6_0-freebsd-amd64.tar.gz" ]
    [ -f "${out_fbsd}/build-metadata.json" ]

    # Without --phar exercises need_staging=1 branch
    forge_stage_and_build_phar() { cp "${prebuilt_phar}" "$2"; }
    FORGE_COMPOSER_BIN="/bin/echo" FORGE_SKIP_PECL=1 FORGE_SKIP_VERIFY=1 forge_build_freebsd_native --tag v8_6_0 --php 8.5.13 --arch amd64 --output-dir "${FIXTURE_DIR}/out-fbsd2" --work-dir "${FIXTURE_DIR}/fbsd-work2" --skip-pkg
}
