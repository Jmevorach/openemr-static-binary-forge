#!/usr/bin/env bats

load test_helper

setup() {
    setup_fixture_env
}

teardown() {
    teardown_fixture_env
}

@test "all 56 platform wrapper scripts execute cleanly with stubbed backends" {
    # Prepare shared artifacts in ARTIFACT_DIR for macos, linux, and freebsd
    create_valid_openemr_phar "${ARTIFACT_DIR}/openemr-v8_6_0.phar" "v8_6_0"
    create_stub_php_sapis "${ARTIFACT_DIR}" macos arm64 v8_6_0 8.5.13
    create_stub_php_sapis "${ARTIFACT_DIR}" linux amd64 v8_6_0 8.5.13
    create_stub_php_sapis "${ARTIFACT_DIR}" freebsd amd64 v8_6_0 8.5.13

    export FORGE_ARTIFACT_SEARCH_DIR="${ARTIFACT_DIR}"
    export FORGE_EXTRACT_DIR="${FIXTURE_DIR}/extracted"
    export FORGE_OPENEMR_DOCROOT="${FIXTURE_DIR}/extracted"
    export FORGE_APACHE_CONF_DIR="${FIXTURE_DIR}/apache-conf"
    export FORGE_APACHE_LOG_DIR="${FIXTURE_DIR}/apache-logs"
    export FORGE_FPM_CONF_OUT="${FIXTURE_DIR}/generated-fpm.conf"
    export FORGE_FPM_CONF_OVERRIDE="${FIXTURE_DIR}/generated-fpm.conf"
    export FORGE_WRAPPER_EXTRACT_DIR="${FIXTURE_DIR}/wrapper-ext"
    export FORGE_OUTPUT_DIR_OVERRIDE="${FIXTURE_DIR}/build-out"
    export FORGE_COPY_ROOT_DIR="${FIXTURE_DIR}/copy-root"
    export FORGE_FREEBSD_DIST_DIR="${FIXTURE_DIR}/fbsd-dist"
    export FORGE_VM_CACHE_DIR="${FIXTURE_DIR}/fbsd-vm-cache"
    mkdir -p "${FORGE_COPY_ROOT_DIR}" "${FORGE_FREEBSD_DIST_DIR}/pkg/openemr-v8_6_0-freebsd-amd64" "${FORGE_VM_CACHE_DIR}"

    tar -czf "${FORGE_FREEBSD_DIST_DIR}/openemr-v8_6_0-freebsd-amd64.tar.gz" -C "${FORGE_FREEBSD_DIST_DIR}/pkg" openemr-v8_6_0-freebsd-amd64
    printf "cached" > "${FORGE_VM_CACHE_DIR}/FreeBSD-15.1-RELEASE-amd64-ufs.qcow2"
    cp "${REPO_ROOT}/config/apache/php-fpm.conf.tpl" "${FORGE_FPM_CONF_OUT}"

    # Stubs for external tools
    cat > "${STUB_BIN_DIR}/spc" <<EOF
#!/usr/bin/env bash
if [[ "\$1" == "build" ]]; then
    mkdir -p buildroot/bin
    cp "${ARTIFACT_DIR}/php-cli-v8_6_0-macos-arm64" buildroot/bin/php
    cp "${ARTIFACT_DIR}/php-cgi-v8_6_0-macos-arm64" buildroot/bin/php-cgi
    cp "${ARTIFACT_DIR}/php-fpm-v8_6_0-macos-arm64" buildroot/bin/php-fpm
fi
if [[ "\$1" == "micro:combine" ]]; then cp "\$2" "\$4"; chmod +x "\$4"; fi
exit 0
EOF
    cat > "${STUB_BIN_DIR}/docker" <<'EOF'
#!/usr/bin/env bash
if [[ "$1" == "run" ]]; then
    for arg in "$@"; do
        if [[ "${arg}" == *":/output" ]]; then
            out="${arg%:/output}"
            for arch in amd64 arm64; do
                for f in "openemr-v8_6_0-linux-${arch}" "php-cli-v8_6_0-linux-${arch}" "php-cgi-v8_6_0-linux-${arch}" "php-fpm-v8_6_0-linux-${arch}" "openemr-v8_6_0.phar" "openemr.phar"; do
                    printf "x" > "${out}/${f}"
                done
            done
        fi
    done
fi
exit 0
EOF
    for stub in ab apachectl apache2ctl a2enmod a2ensite chown expect qemu-system-x86_64 qemu-system-aarch64 py-http-stub; do
        printf "#!/bin/sh\nexit 0\n" > "${STUB_BIN_DIR}/${stub}"
        chmod +x "${STUB_BIN_DIR}/${stub}"
    done
    export FORGE_PYTHON_BIN="${STUB_BIN_DIR}/py-http-stub"
    cat > "${STUB_BIN_DIR}/gosu" <<'EOF'
#!/bin/sh
shift
exec "$@"
EOF
    chmod +x "${STUB_BIN_DIR}/gosu"
    cat > "${STUB_BIN_DIR}/curl" <<'EOF'
#!/usr/bin/env bash
while [[ $# -gt 0 ]]; do
    if [[ "$1" == "-o" ]]; then printf "ok" > "$2"; exit 0; fi
    shift
done
EOF
    chmod +x "${STUB_BIN_DIR}/spc" "${STUB_BIN_DIR}/docker" "${STUB_BIN_DIR}/gosu" "${STUB_BIN_DIR}/curl"
    export FORGE_SPC_BIN="${STUB_BIN_DIR}/spc"
    export FORGE_SKIP_VERIFY=1

    # 1. mac_os wrappers (13 scripts)
    "${REPO_ROOT}/mac_os/build-macos.sh" --phar "${ARTIFACT_DIR}/openemr-v8_6_0.phar" --arch arm64
    "${REPO_ROOT}/mac_os/run-web-server.sh" 8080
    "${REPO_ROOT}/mac_os/apache_cgi/extract-openemr.sh" -y "${FORGE_OPENEMR_DOCROOT}"
    "${REPO_ROOT}/mac_os/apache_cgi/php-wrapper.sh"
    "${REPO_ROOT}/mac_os/apache_cgi/setup-apache-config.sh"
    "${REPO_ROOT}/mac_os/apache_cgi/test-cgi-setup.sh"
    "${REPO_ROOT}/mac_os/apache_cgi/benchmark.sh"
    "${REPO_ROOT}/mac_os/apache_fpm/extract-openemr.sh" "${FORGE_OPENEMR_DOCROOT}"
    "${REPO_ROOT}/mac_os/apache_fpm/setup-apache-config.sh"
    "${REPO_ROOT}/mac_os/apache_fpm/run-fpm.sh"
    "${REPO_ROOT}/mac_os/apache_fpm/test-fpm-setup.sh"
    "${REPO_ROOT}/mac_os/apache_fpm/benchmark.sh"

    # 2. linux_amd64 & linux_arm64 wrappers (16 scripts each = 32 scripts)
    for ldir in linux_amd64 linux_arm64; do
        "${REPO_ROOT}/${ldir}/build-linux.sh" --phar "${ARTIFACT_DIR}/openemr-v8_6_0.phar"
        "${REPO_ROOT}/${ldir}/run-web-server.sh" 8080
        "${REPO_ROOT}/${ldir}/run-fpm.sh"
        FORGE_PHP_BIN="${ARTIFACT_DIR}/php-cli-v8_6_0-linux-amd64" "${REPO_ROOT}/${ldir}/docker-entrypoint-wrapper.sh" "${ARTIFACT_DIR}/openemr-v8_6_0.phar" "${FORGE_WRAPPER_EXTRACT_DIR}" 8080
        "${REPO_ROOT}/${ldir}/apache_cgi/extract-openemr.sh" -y "${FORGE_OPENEMR_DOCROOT}"
        "${REPO_ROOT}/${ldir}/apache_cgi/php-wrapper.sh"
        "${REPO_ROOT}/${ldir}/apache_cgi/setup-apache-config.sh"
        "${REPO_ROOT}/${ldir}/apache_cgi/test-cgi-setup.sh"
        "${REPO_ROOT}/${ldir}/apache_cgi/benchmark.sh"
        "${REPO_ROOT}/${ldir}/apache_cgi/run-apache-docker.sh"
        "${REPO_ROOT}/${ldir}/apache_fpm/extract-openemr.sh" -y "${FORGE_OPENEMR_DOCROOT}"
        "${REPO_ROOT}/${ldir}/apache_fpm/setup-apache-config.sh"
        "${REPO_ROOT}/${ldir}/apache_fpm/run-fpm.sh"
        "${REPO_ROOT}/${ldir}/apache_fpm/test-fpm-setup.sh"
        "${REPO_ROOT}/${ldir}/apache_fpm/benchmark.sh"
        "${REPO_ROOT}/${ldir}/apache_fpm/run-fpm-docker.sh"
    done

    # 3. freebsd wrappers (16 scripts)
    "${REPO_ROOT}/freebsd/run-web-server.sh" 8080
    "${REPO_ROOT}/freebsd/run-freebsd-vm.sh" --arch amd64
    "${REPO_ROOT}/freebsd/run-freebsd-apache.sh" --arch amd64
    "${REPO_ROOT}/freebsd/run-freebsd-fpm.sh" --arch amd64
    "${REPO_ROOT}/freebsd/verify-apache-setup.sh" --arch amd64
    "${REPO_ROOT}/freebsd/build-freebsd.sh" v8_6_0 15.1 8.5 --arch amd64
    "${REPO_ROOT}/freebsd/apache_cgi/extract-openemr.sh" -y "${FORGE_OPENEMR_DOCROOT}"
    "${REPO_ROOT}/freebsd/apache_cgi/php-wrapper.sh"
    "${REPO_ROOT}/freebsd/apache_cgi/setup-apache-config.sh"
    "${REPO_ROOT}/freebsd/apache_cgi/test-cgi-setup.sh"
    "${REPO_ROOT}/freebsd/apache_cgi/benchmark.sh"
    "${REPO_ROOT}/freebsd/apache_fpm/extract-openemr.sh" "${FORGE_OPENEMR_DOCROOT}"
    "${REPO_ROOT}/freebsd/apache_fpm/setup-apache-config.sh"
    "${REPO_ROOT}/freebsd/apache_fpm/run-fpm.sh"
    "${REPO_ROOT}/freebsd/apache_fpm/test-fpm-setup.sh"
    "${REPO_ROOT}/freebsd/apache_fpm/benchmark.sh"
}
