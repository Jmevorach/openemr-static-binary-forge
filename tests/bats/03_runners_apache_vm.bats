#!/usr/bin/env bats

load test_helper

setup() {
    setup_fixture_env
}

teardown() {
    teardown_fixture_env
}

@test "runners.sh covers builtin server, linux compose, fpm, and docker entrypoints" {
    source "${REPO_ROOT}/scripts/lib/runners.sh"
    source "${REPO_ROOT}/scripts/lib/runners.sh"

    local pdir="${FIXTURE_DIR}/plat"
    mkdir -p "${pdir}"

    # Error branches when binaries/PHAR are missing
    run forge_run_builtin_server macos "${pdir}" 8080
    [ "$status" -eq 1 ]

    create_stub_php_sapis "${pdir}" macos arm64 v8_6_0 8.5.13
    run forge_run_builtin_server macos "${pdir}" 8080
    [ "$status" -eq 1 ]

    create_valid_openemr_phar "${pdir}/openemr-v8_6_0.phar" "v8_6_0"
    cp "${REPO_ROOT}/config/php.ini" "${pdir}/php.ini"
    mkdir -p "${pdir}/lib"
    forge_run_builtin_server macos "${pdir}" 8085 | grep -q "MOCK_BUILTIN_SERVER"

    # Second run skips extraction and exercises dist/lib branch
    rm -rf "${pdir}/lib"
    mkdir -p "${pdir}/dist/lib"
    forge_run_builtin_server macos "${pdir}" 8085 | grep -q "MOCK_BUILTIN_SERVER"

    # Linux compose: docker down, missing CLI, missing micro, missing PHAR, and success
    cat > "${STUB_BIN_DIR}/docker" <<'EOF'
#!/usr/bin/env bash
if [[ "${DOCKER_DOWN:-0}" == "1" ]]; then exit 1; fi
echo "DOCKER_OK $*"
EOF
    chmod +x "${STUB_BIN_DIR}/docker"

    local ldir="${FIXTURE_DIR}/linux"
    mkdir -p "${ldir}"
    DOCKER_DOWN=1 run forge_run_linux_compose "${ldir}" amd64 8080
    [ "$status" -eq 1 ]
    run forge_run_linux_compose "${ldir}" amd64 8080
    [ "$status" -eq 1 ]

    create_stub_php_sapis "${ldir}" linux amd64 v8_6_0 8.5.13
    rm -f "${ldir}/openemr-v8_6_0-linux-amd64"
    run forge_run_linux_compose "${ldir}" amd64 8080
    [ "$status" -eq 1 ]

    create_stub_php_sapis "${ldir}" linux amd64 v8_6_0 8.5.13
    run forge_run_linux_compose "${ldir}" amd64 8080
    [ "$status" -eq 1 ]

    create_valid_openemr_phar "${ldir}/openemr-v8_6_0.phar" "v8_6_0"
    forge_run_linux_compose "${ldir}" amd64 8088 | grep -q "DOCKER_OK compose"

    # FPM runner: missing binary, system php-fpm fallback, missing conf, and success with php.ini + lib/
    FORGE_SYSTEM_FPM_BIN="/nonexistent/php-fpm" run forge_run_fpm freebsd "${FIXTURE_DIR}/empty" "${FIXTURE_DIR}/missing.conf"
    [ "$status" -eq 1 ]
    run forge_run_fpm macos "${pdir}" "${FIXTURE_DIR}/missing.conf"
    [ "$status" -eq 1 ]

    mkdir -p "${pdir}/lib"
    cp "${REPO_ROOT}/config/apache/php-fpm.conf.tpl" "${pdir}/fpm.conf"
    forge_run_fpm macos "${pdir}" "${pdir}/fpm.conf" | grep -q "MOCK_FPM_EXEC"
    FORGE_SYSTEM_FPM_BIN="${pdir}/php-fpm-v8_6_0-macos-arm64" forge_run_fpm freebsd "${FIXTURE_DIR}/empty" "${pdir}/fpm.conf" | grep -q "MOCK_FPM_EXEC"

    # Docker entrypoint wrapper & entrypoint (including container php.ini)
    cat > "${STUB_BIN_DIR}/gosu" <<'EOF'
#!/usr/bin/env bash
shift
"$@"
EOF
    cat > "${STUB_BIN_DIR}/chown" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    chmod +x "${STUB_BIN_DIR}/gosu" "${STUB_BIN_DIR}/chown"

    FORGE_CHOWN_BIN="${STUB_BIN_DIR}/chown" FORGE_GOSU_BIN="${STUB_BIN_DIR}/gosu" forge_docker_entrypoint_wrapper "${FIXTURE_DIR}/app/extracted" "openemr" echo "WRAPPER_OK" | grep -q "WRAPPER_OK"

    FORGE_CONTAINER_PHP_INI="${pdir}/php.ini" FORGE_PHP_BIN="${ldir}/php-cli-v8_6_0-linux-amd64" forge_docker_entrypoint "${ldir}/openemr-v8_6_0.phar" "${FIXTURE_DIR}/container-ext" 8080 | grep -q "MOCK_BUILTIN_SERVER"
}

@test "apache.sh covers extract, cgi wrapper, setup, smoke tests, benchmark, and docker apache" {
    source "${REPO_ROOT}/scripts/lib/apache.sh"
    source "${REPO_ROOT}/scripts/lib/apache.sh"

    local pdir="${FIXTURE_DIR}/linux"
    local cdir="${pdir}/apache_cgi"
    local fdir="${pdir}/apache_fpm"
    mkdir -p "${cdir}" "${fdir}"
    printf "#!/usr/bin/env bash\nexit 0\n" > "${cdir}/php-wrapper.sh"

    # Extract error & interactive branches
    run forge_extract_for_apache linux "${cdir}"
    [ "$status" -eq 1 ]

    create_stub_php_sapis "${pdir}" linux amd64 v8_6_0 8.5.13
    run forge_extract_for_apache linux "${cdir}"
    [ "$status" -eq 1 ]

    create_valid_openemr_phar "${pdir}/openemr-v8_6_0.phar" "v8_6_0"
    mkdir -p "${pdir}/lib" "${pdir}/openemr-extracted"

    run bash -c "source '${REPO_ROOT}/scripts/lib/apache.sh'; printf 'n\n' | forge_extract_for_apache linux '${cdir}'"
    [ "$status" -eq 1 ]

    printf 'y\n' | forge_extract_for_apache linux "${cdir}"
    rm -rf "${pdir}/lib"
    mkdir -p "${pdir}/dist/lib"
    forge_extract_for_apache linux "${cdir}" -y "${pdir}/openemr-extracted"

    # CGI wrapper: missing binary, .. traversal, outside docroot, and valid execution
    run forge_cgi_wrapper freebsd "${FIXTURE_DIR}/empty"
    [ "$status" -eq 1 ]

    SCRIPT_FILENAME="/var/www/../etc/passwd" run forge_cgi_wrapper linux "${pdir}"
    [ "$status" -eq 1 ]

    DOCUMENT_ROOT="/var/www/openemr" SCRIPT_FILENAME="/etc/passwd" run forge_cgi_wrapper linux "${pdir}"
    [ "$status" -eq 1 ]

    DOCUMENT_ROOT="${pdir}/openemr-extracted" SCRIPT_FILENAME="${pdir}/openemr-extracted/index.php" forge_cgi_wrapper linux "${pdir}" | grep -q "MOCK_CGI_EXEC"

    # Apache layouts & setup (missing docroot + linux/macos/freebsd CGI & FPM)
    run forge_default_apache_layout solaris
    [ "$status" -eq 1 ]

    FORGE_OPENEMR_DOCROOT="${FIXTURE_DIR}/no-docroot" run forge_setup_apache linux cgi "${cdir}"
    [ "$status" -eq 1 ]

    cat > "${STUB_BIN_DIR}/a2enmod" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    cat > "${STUB_BIN_DIR}/a2ensite" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    cat > "${STUB_BIN_DIR}/apache2ctl" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    chmod +x "${STUB_BIN_DIR}/a2enmod" "${STUB_BIN_DIR}/a2ensite" "${STUB_BIN_DIR}/apache2ctl"

    FORGE_APACHE_CONF_DIR="${FIXTURE_DIR}/conf" FORGE_APACHE_LOG_DIR="${FIXTURE_DIR}/logs" forge_setup_apache linux cgi "${cdir}"
    FORGE_APACHE_CONF_DIR="${FIXTURE_DIR}/conf" FORGE_APACHE_LOG_DIR="${FIXTURE_DIR}/logs" forge_setup_apache linux fpm "${fdir}"
    rm -f "${STUB_BIN_DIR}/apache2ctl"
    cat > "${STUB_BIN_DIR}/apachectl" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
    chmod +x "${STUB_BIN_DIR}/apachectl"
    FORGE_APACHE2CTL_CANDIDATE="no-apache2ctl" FORGE_APACHE_CONF_DIR="${FIXTURE_DIR}/conf-mac" FORGE_APACHE_LOG_DIR="${FIXTURE_DIR}/logs" forge_setup_apache macos cgi "${cdir}"
    FORGE_APACHE2CTL_CANDIDATE="no-apache2ctl" FORGE_APACHE_CONF_DIR="${FIXTURE_DIR}/conf-fbsd" FORGE_APACHE_LOG_DIR="${FIXTURE_DIR}/logs" forge_setup_apache freebsd fpm "${fdir}"

    # CGI & FPM setup tests (pass & fail)
    mkdir -p "${pdir}/lib"
    forge_test_cgi_setup linux "${cdir}"
    forge_test_fpm_setup linux "${fdir}"

    FORGE_OPENEMR_DOCROOT="${FIXTURE_DIR}/missing" run forge_test_cgi_setup linux "${cdir}"
    [ "$status" -eq 1 ]
    run forge_test_cgi_setup freebsd "${FIXTURE_DIR}/empty/sub"
    [ "$status" -eq 1 ]
    run forge_test_fpm_setup freebsd "${FIXTURE_DIR}/empty/sub"
    [ "$status" -eq 1 ]

    # Benchmark & Apache Docker
    FORGE_AB_BIN="nonexistent-ab" run forge_run_benchmark "http://localhost/"
    [ "$status" -eq 1 ]
    cat > "${STUB_BIN_DIR}/ab" <<'EOF'
#!/usr/bin/env bash
echo "AB_OK $*"
EOF
    cat > "${STUB_BIN_DIR}/docker" <<'EOF'
#!/usr/bin/env bash
echo "DOCKER_APACHE $*"
EOF
    chmod +x "${STUB_BIN_DIR}/ab" "${STUB_BIN_DIR}/docker"
    forge_run_benchmark "http://localhost/test.php" | grep -q "AB_OK"
    forge_run_apache_docker "${REPO_ROOT}/linux_amd64" amd64 cgi 8080 | grep -q "DOCKER_APACHE"
}

@test "freebsd_vm.sh covers image prep, port scan, QEMU orchestration, runners, and VM build" {
    source "${REPO_ROOT}/scripts/lib/freebsd_vm.sh"
    source "${REPO_ROOT}/scripts/lib/freebsd_vm.sh"

    forge_freebsd_vm_image_info 15.1 arm64 | grep -q "aarch64"
    forge_freebsd_vm_image_info 15.1 amd64 | grep -q "amd64-ufs.qcow2"

    cat > "${STUB_BIN_DIR}/curl" <<'EOF'
#!/usr/bin/env bash
while [[ $# -gt 0 ]]; do
    if [[ "$1" == "-o" ]]; then printf "img" > "$2"; exit 0; fi
    shift
done
EOF
    cat > "${STUB_BIN_DIR}/xz" <<'EOF'
#!/usr/bin/env bash
target="${!#}"
mv "${target}" "${target%.xz}"
EOF
    cat > "${STUB_BIN_DIR}/qemu-img" <<'EOF'
#!/bin/sh
exit 0
EOF
    cat > "${STUB_BIN_DIR}/qemu-system-x86_64" <<'EOF'
#!/bin/sh
sleep 1
EOF
    cat > "${STUB_BIN_DIR}/qemu-system-aarch64" <<'EOF'
#!/bin/sh
sleep 1
EOF
    cat > "${STUB_BIN_DIR}/expect" <<'EOF'
#!/bin/sh
exit 0
EOF
    local lsof_calls="${FIXTURE_DIR}/lsof-calls"
    echo "0" > "${lsof_calls}"
    cat > "${STUB_BIN_DIR}/lsof" <<EOF
#!/bin/sh
c="\$(cat "${lsof_calls}")"
c=\$(( c + 1 ))
echo "\${c}" > "${lsof_calls}"
[ "\${c}" -eq 1 ]
EOF
    cat > "${STUB_BIN_DIR}/py-http-stub" <<'EOF'
#!/bin/sh
sleep 1
EOF
    chmod +x "${STUB_BIN_DIR}/curl" "${STUB_BIN_DIR}/xz" "${STUB_BIN_DIR}/qemu-img" "${STUB_BIN_DIR}/qemu-system-x86_64" "${STUB_BIN_DIR}/qemu-system-aarch64" "${STUB_BIN_DIR}/expect" "${STUB_BIN_DIR}/lsof" "${STUB_BIN_DIR}/py-http-stub"
    export FORGE_PYTHON_BIN="${STUB_BIN_DIR}/py-http-stub"

    [ "$(forge_find_free_port 19000)" = "19001" ]

    local fdir="${FIXTURE_DIR}/fbsd"
    mkdir -p "${fdir}/dist" "${fdir}/apache_cgi" "${fdir}/apache_fpm"
    cp "${REPO_ROOT}/freebsd/router.php" "${fdir}/router.php"
    cp "${REPO_ROOT}/freebsd/php.ini" "${fdir}/php.ini"
    touch "${FIXTURE_DIR}/fake-bios.fd"
    export FORGE_UEFI_BIOS="${FIXTURE_DIR}/fake-bios.fd"

    # First disk prep downloads; second uses cached image
    forge_prepare_freebsd_vm_disk "${fdir}" 15.1 amd64 "${FIXTURE_DIR}/vmw1" 0
    forge_prepare_freebsd_vm_disk "${fdir}" 15.1 amd64 "${FIXTURE_DIR}/vmw2" 0

    # Tarball arch selection branches
    [ "$(forge_select_freebsd_tarball_arch "${fdir}" amd64)" = "amd64" ]
    forge_select_freebsd_tarball_arch "${fdir}" >/dev/null

    # Missing tarball error + help/unknown flags
    forge_freebsd_vm_runner_cli builtin "${fdir}" --help | grep -q "Usage:"
    run forge_freebsd_vm_runner_cli builtin "${fdir}" --bad-opt
    [ "$status" -eq 1 ]
    run forge_freebsd_vm_runner_cli builtin "${fdir}" -p 8080 -v 15.1 -m 4 -c 2 --arch amd64 --fresh --debug
    [ "$status" -eq 1 ]

    # Create both arm64 & amd64 tarballs and run builtin, verify, apache_cgi, apache_fpm
    mkdir -p "${FIXTURE_DIR}/pkg/openemr-v8_6_0-freebsd-arm64"
    tar -czf "${fdir}/dist/openemr-v8_6_0-freebsd-arm64.tar.gz" -C "${FIXTURE_DIR}/pkg" openemr-v8_6_0-freebsd-arm64
    [ "$(forge_select_freebsd_tarball_arch "${fdir}")" = "arm64" ]
    FORGE_UNAME_S=Darwin FORGE_HOST_ARCH=arm64 forge_freebsd_vm_runner_cli builtin "${fdir}" --arch arm64
    FORGE_UNAME_S=Linux FORGE_HOST_ARCH=amd64 forge_freebsd_vm_runner_cli builtin "${fdir}" --arch arm64

    mkdir -p "${FIXTURE_DIR}/pkg/openemr-v8_6_0-freebsd-amd64"
    tar -czf "${fdir}/dist/openemr-v8_6_0-freebsd-amd64.tar.gz" -C "${FIXTURE_DIR}/pkg" openemr-v8_6_0-freebsd-amd64
    [ "$(forge_select_freebsd_tarball_arch "${fdir}")" = "amd64" ]
    FORGE_UNAME_S=Darwin FORGE_HOST_ARCH=amd64 forge_freebsd_vm_runner_cli verify "${fdir}"
    forge_freebsd_vm_runner_cli apache_cgi "${fdir}"
    forge_freebsd_vm_runner_cli apache_fpm "${fdir}"

    # VM build CLI: help, invalid, native FreeBSD shortcut, and QEMU host flow + pull hook
    forge_freebsd_vm_build_cli "${fdir}" --help | grep -q "Usage:"
    run forge_freebsd_vm_build_cli "${fdir}" --invalid
    [ "$status" -eq 1 ]

    cat > "${STUB_BIN_DIR}/guest-builder-noop.sh" <<'EOF'
#!/bin/sh
exit 0
EOF
    chmod +x "${STUB_BIN_DIR}/guest-builder-noop.sh"
    FORGE_UNAME_S=FreeBSD FORGE_GUEST_BUILDER_SCRIPT="${STUB_BIN_DIR}/guest-builder-noop.sh" forge_freebsd_vm_build_cli "${fdir}" v8_6_0

    mkdir -p "${FIXTURE_DIR}/root-out"
    FORGE_COPY_ROOT_DIR="${FIXTURE_DIR}/root-out" forge_freebsd_vm_build_cli "${fdir}" v8_6_0 15.1 8.5 --arch amd64 --debug
    [ -f "${FIXTURE_DIR}/root-out/php-fpm-v8_6_0-freebsd-amd64" ]
}
