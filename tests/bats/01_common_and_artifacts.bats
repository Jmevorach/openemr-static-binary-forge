#!/usr/bin/env bats

load test_helper

setup() {
    setup_fixture_env
}

teardown() {
    teardown_fixture_env
}

@test "common.sh covers logging, arch normalization, resource detection, retry, exec, and templates" {
    source "${REPO_ROOT}/scripts/lib/common.sh"
    # Second source exercises the FORGE_COMMON_LOADED guard
    source "${REPO_ROOT}/scripts/lib/common.sh"

    [ "$(forge_repo_root)" = "${REPO_ROOT}" ]
    forge_log_info "info msg" | grep -q "info msg"
    forge_log_ok "ok msg" | grep -q "ok msg"
    forge_log_warn "warn msg" 2>&1 | grep -q "WARNING: warn msg"
    forge_log_error "err msg" 2>&1 | grep -q "ERROR: err msg"

    [ "$(forge_normalize_arch x86_64)" = "amd64" ]
    [ "$(forge_normalize_arch amd64)" = "amd64" ]
    [ "$(forge_normalize_arch arm64)" = "arm64" ]
    [ "$(forge_normalize_arch aarch64)" = "arm64" ]
    run forge_normalize_arch mips64
    [ "$status" -eq 1 ]

    [ "$(forge_spc_arch amd64)" = "x86_64" ]
    [ "$(forge_spc_arch arm64)" = "aarch64" ]
    run forge_spc_arch invalid_arch
    [ "$status" -eq 1 ]

    # CPU detection branches: override, nproc, sysctl, fallback
    [ "$(FORGE_CPU_CORES=6 forge_detect_cores)" = "6" ]
    forge_detect_cores >/dev/null

    cat > "${STUB_BIN_DIR}/sysctl" <<'EOF'
#!/bin/sh
if [ "$2" = "hw.ncpu" ]; then echo 4; exit 0; fi
if [ "$2" = "hw.memsize" ]; then echo 17179869184; exit 0; fi
exit 1
EOF
    chmod +x "${STUB_BIN_DIR}/sysctl"
    [ "$(FORGE_CPU_CORES="" FORGE_NPROC_BIN="no-nproc" FORGE_SYSCTL_BIN="${STUB_BIN_DIR}/sysctl" forge_detect_cores)" = "4" ]
    [ "$(FORGE_CPU_CORES="" FORGE_NPROC_BIN="no-nproc" FORGE_SYSCTL_BIN="no-sysctl" forge_detect_cores)" = "2" ]

    # RAM detection branches: override, meminfo, sysctl, fallback
    [ "$(FORGE_RAM_GB=16 forge_detect_ram_gb)" = "16" ]
    printf "MemTotal:       16777216 kB\n" > "${FIXTURE_DIR}/meminfo"
    [ "$(FORGE_RAM_GB="" FORGE_MEMINFO_FILE="${FIXTURE_DIR}/meminfo" forge_detect_ram_gb)" = "16" ]
    [ "$(FORGE_RAM_GB="" FORGE_MEMINFO_FILE="/no/meminfo" FORGE_SYSCTL_BIN="${STUB_BIN_DIR}/sysctl" forge_detect_ram_gb)" = "16" ]
    [ "$(FORGE_RAM_GB="" FORGE_MEMINFO_FILE="/no/meminfo" FORGE_SYSCTL_BIN="no-sysctl" forge_detect_ram_gb)" = "8" ]

    # Parallel jobs & composer memory branches
    [ "$(PARALLEL_JOBS=5 forge_parallel_jobs)" = "5" ]
    [ "$(PARALLEL_JOBS="" FORGE_CPU_CORES=1 forge_parallel_jobs)" = "2" ]
    [ "$(PARALLEL_JOBS="" FORGE_CPU_CORES=8 forge_parallel_jobs)" = "8" ]

    [ "$(COMPOSER_MEMORY_LIMIT=3G forge_composer_memory_limit)" = "3G" ]
    [ "$(COMPOSER_MEMORY_LIMIT="" FORGE_RAM_GB=16 forge_composer_memory_limit)" = "4G" ]
    [ "$(COMPOSER_MEMORY_LIMIT="" FORGE_RAM_GB=1 forge_composer_memory_limit)" = "1G" ]

    # forge_exec with FORGE_NO_EXEC=1 and FORGE_NO_EXEC=0
    FORGE_NO_EXEC=1 forge_exec true
    ( FORGE_NO_EXEC=0 forge_exec true )

    # forge_retry: fail once then succeed, and fail all attempts
    local counter_file="${FIXTURE_DIR}/counter"
    echo "0" > "${counter_file}"
    flaky_fn() {
        local n
        n="$(cat "${counter_file}")"
        n=$(( n + 1 ))
        echo "${n}" > "${counter_file}"
        [[ "${n}" -ge 2 ]]
    }
    forge_retry 3 0 flaky_fn
    run forge_retry 2 0 false
    [ "$status" -eq 1 ]

    # forge_render_template
    printf "Hello __NAME__ on __PORT__\n" > "${FIXTURE_DIR}/tpl.txt"
    forge_render_template "${FIXTURE_DIR}/tpl.txt" "${FIXTURE_DIR}/out/rendered.txt" "__NAME__" "World" "__PORT__" "8080"
    [ "$(cat "${FIXTURE_DIR}/out/rendered.txt")" = "Hello World on 8080" ]
}

@test "artifacts.sh covers discovery fallbacks and SAPI verification branches" {
    source "${REPO_ROOT}/scripts/lib/artifacts.sh"
    source "${REPO_ROOT}/scripts/lib/artifacts.sh"

    run forge_find_first_match "${FIXTURE_DIR}/does-not-exist" "*.phar"
    [ "$status" -eq 1 ]
    run forge_find_phar "${FIXTURE_DIR}/empty"
    [ "$status" -eq 1 ]
    run forge_find_sapi_binary cli linux "${FIXTURE_DIR}/empty"
    [ "$status" -eq 1 ]
    run forge_find_micro_binary linux "${FIXTURE_DIR}/empty"
    [ "$status" -eq 1 ]

    # Plain openemr.phar + bin/php + php-linux + php + openemr launcher fallbacks
    mkdir -p "${FIXTURE_DIR}/d1" "${FIXTURE_DIR}/d2/bin" "${FIXTURE_DIR}/d3" "${FIXTURE_DIR}/d4"
    touch "${FIXTURE_DIR}/d1/openemr.phar"
    [ "$(forge_find_phar "${FIXTURE_DIR}/d1")" = "${FIXTURE_DIR}/d1/openemr.phar" ]

    printf "#!/bin/sh\n" > "${FIXTURE_DIR}/d2/bin/php"
    chmod +x "${FIXTURE_DIR}/d2/bin/php"
    [ "$(forge_find_sapi_binary cli freebsd "${FIXTURE_DIR}/d2")" = "${FIXTURE_DIR}/d2/bin/php" ]

    printf "#!/bin/sh\n" > "${FIXTURE_DIR}/d3/php-linux"
    chmod +x "${FIXTURE_DIR}/d3/php-linux"
    [ "$(forge_find_sapi_binary cli linux "${FIXTURE_DIR}/d3")" = "${FIXTURE_DIR}/d3/php-linux" ]

    printf "#!/bin/sh\n" > "${FIXTURE_DIR}/d4/php-fpm"
    printf "#!/bin/sh\n" > "${FIXTURE_DIR}/d4/openemr"
    chmod +x "${FIXTURE_DIR}/d4/php-fpm" "${FIXTURE_DIR}/d4/openemr"
    [ "$(forge_find_sapi_binary fpm freebsd "${FIXTURE_DIR}/d4")" = "${FIXTURE_DIR}/d4/php-fpm" ]
    [ "$(forge_find_micro_binary freebsd "${FIXTURE_DIR}/d4")" = "${FIXTURE_DIR}/d4/openemr" ]

    # Verify built SAPIs: missing artifact, wrong PHP version, missing extension, and full pass with lib_dir
    local vdir="${FIXTURE_DIR}/verify"
    mkdir -p "${vdir}/libs"
    run forge_verify_built_sapis "${vdir}" linux amd64 v8_6_0 8.5
    [ "$status" -eq 1 ]

    create_valid_openemr_phar "${vdir}/openemr-v8_6_0.phar" "v8_6_0"
    create_stub_php_sapis "${vdir}" linux amd64 v8_6_0 8.5.13
    [ "$(forge_find_micro_binary linux "${vdir}")" = "${vdir}/openemr-v8_6_0-linux-amd64" ]

    run forge_verify_built_sapis "${vdir}" linux amd64 v8_6_0 8.4
    [ "$status" -eq 1 ]

    forge_verify_built_sapis "${vdir}" linux amd64 v8_6_0 8.5 "${vdir}/libs"
    [ -f "${vdir}/build-metadata.json" ]

    # Missing extension branch
    sed -i.bak 's/sodium//; s/zip/other_ext/' "${vdir}/php-cli-v8_6_0-linux-amd64"
    rm -f "${vdir}/php-cli-v8_6_0-linux-amd64.bak"
    run forge_verify_built_sapis "${vdir}" linux amd64 v8_6_0 8.5
    [ "$status" -eq 1 ]
}
