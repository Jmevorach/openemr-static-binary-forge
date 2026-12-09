#!/usr/bin/env bash
# Shared QEMU VM host orchestration for running/building FreeBSD on macOS

if [[ -n "${FORGE_FREEBSD_VM_LOADED:-}" ]]; then
    return 0
fi
FORGE_FREEBSD_VM_LOADED=1

# shellcheck source=scripts/lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/common.sh"

forge_freebsd_vm_image_info() {
    local freebsd_ver="$1"
    local arch="$2"
    local norm_arch vm_arch img_name
    norm_arch="$(forge_normalize_arch "${arch}")"
    if [[ "${norm_arch}" == "arm64" ]]; then
        vm_arch="aarch64"
        img_name="FreeBSD-${freebsd_ver}-RELEASE-arm64-aarch64-ufs.qcow2"
    else
        vm_arch="amd64"
        img_name="FreeBSD-${freebsd_ver}-RELEASE-amd64-ufs.qcow2"
    fi
    local url="https://download.freebsd.org/releases/VM-IMAGES/${freebsd_ver}-RELEASE/${vm_arch}/Latest/${img_name}.xz"
    printf "%s|%s|%s\n" "${norm_arch}" "${img_name}" "${url}"
}

forge_prepare_freebsd_vm_disk() {
    local freebsd_dir="$1"
    local freebsd_ver="$2"
    local arch="$3"
    local work_dir="$4"
    local force_fresh="${5:-0}"

    local info norm_arch img_name url
    info="$(forge_freebsd_vm_image_info "${freebsd_ver}" "${arch}")"
    IFS='|' read -r norm_arch img_name url <<< "${info}"

    local cache_dir="${FORGE_VM_CACHE_DIR:-${freebsd_dir}/vm-images}"
    local cached_img="${cache_dir}/${img_name}"
    local runtime_img="${work_dir}/${img_name}"
    local curl_bin="${FORGE_CURL_BIN:-curl}"
    local xz_bin="${FORGE_XZ_BIN:-xz}"
    local qemu_img_bin="${FORGE_QEMU_IMG_BIN:-qemu-img}"

    mkdir -p "${cache_dir}" "${work_dir}"
    if [[ "${force_fresh}" != "1" && -f "${cached_img}" ]]; then
        cp -f "${cached_img}" "${runtime_img}"
        printf "%s\n" "${runtime_img}"
        return 0
    fi

    local dl_cmd=("${curl_bin}" -fsSL -o "${runtime_img}.xz" "${url}")
    forge_retry 3 "${FORGE_RETRY_DELAY:-3}" "${dl_cmd[@]}"
    "${xz_bin}" -df "${runtime_img}.xz"
    "${qemu_img_bin}" resize "${runtime_img}" 30G >/dev/null
    cp -f "${runtime_img}" "${cached_img}"
    printf "%s\n" "${runtime_img}"
}

forge_find_free_port() {
    local start_port="$1"
    local port="${start_port}"
    local lsof_bin="${FORGE_LSOF_BIN:-lsof}"
    while "${lsof_bin}" -Pi ":${port}" -t >/dev/null 2>&1; do
        port=$(( port + 1 ))
    done
    printf "%s\n" "${port}"
}

forge_boot_and_run_freebsd_vm() {
    local guest_arch="$1"
    local disk_image="$2"
    local shared_dir="$3"
    local guest_script="$4"
    local host_fwd_port="$5"
    local guest_fwd_port="$6"
    local done_marker="$7"
    local keep_alive="$8"
    local mem_gb="${9:-8}"
    local cpus="${10:-4}"

    local norm_arch host_arch uname_s repo_root
    norm_arch="$(forge_normalize_arch "${guest_arch}")"
    host_arch="$(forge_normalize_arch "${FORGE_HOST_ARCH:-$(uname -m)}")"
    uname_s="${FORGE_UNAME_S:-$(uname)}"
    repo_root="$(forge_repo_root)"

    local http_port serial_port
    http_port="$(forge_find_free_port "${FORGE_VM_HTTP_START_PORT:-18080}")"
    serial_port="$(forge_find_free_port "${FORGE_VM_SERIAL_START_PORT:-14444}")"

    cp -f "${guest_script}" "${shared_dir}/guest-task.sh"

    local py_bin="${FORGE_PYTHON_BIN:-python3}"
    "${py_bin}" -m http.server "${http_port}" --directory "${shared_dir}" </dev/null >/dev/null 2>&1 3>&- &
    local http_pid=$!

    local qemu_bin accel_args=()
    if [[ "${norm_arch}" == "arm64" ]]; then
        qemu_bin="${FORGE_QEMU_BIN:-qemu-system-aarch64}"
        if [[ "${uname_s}" == "Darwin" && "${host_arch}" == "arm64" ]]; then
            accel_args=(-cpu host -M "virt,accel=hvf")
        else
            accel_args=(-cpu max -M virt)
        fi
        if [[ -f "${FORGE_UEFI_BIOS:-/opt/homebrew/share/qemu/edk2-aarch64-code.fd}" ]]; then
            accel_args+=(-bios "${FORGE_UEFI_BIOS:-/opt/homebrew/share/qemu/edk2-aarch64-code.fd}")
        fi
    else
        qemu_bin="${FORGE_QEMU_BIN:-qemu-system-x86_64}"
        if [[ "${uname_s}" == "Darwin" && "${host_arch}" == "amd64" ]]; then
            accel_args=(-accel hvf)
        fi
    fi

    local qemu_cmd=("${qemu_bin}" -m "${mem_gb}G" -smp "${cpus}" ${accel_args[@]+"${accel_args[@]}"} -drive "if=virtio,file=${disk_image},id=hd0" -device "virtio-net,netdev=net0" -netdev "user,id=net0,hostfwd=tcp::${host_fwd_port}-:${guest_fwd_port}" -serial "telnet::${serial_port},server,nowait" -display none)
    "${qemu_cmd[@]}" </dev/null > "${shared_dir}/qemu.log" 2>&1 3>&- &
    local qemu_pid=$!

    local expect_bin="${FORGE_EXPECT_BIN:-expect}"
    local rc=0
    FORGE_EXPECT_TIMEOUT="${FORGE_EXPECT_TIMEOUT:-3600}" FORGE_EXPECT_LOG="${shared_dir}/expect.log" FORGE_SERIAL_PORT="${serial_port}" FORGE_GUEST_SCRIPT_URL="http://10.0.2.2:${http_port}/guest-task.sh" FORGE_DONE_MARKER="${done_marker}" FORGE_KEEP_ALIVE="${keep_alive}" "${expect_bin}" "${repo_root}/config/expect/freebsd-vm-command.exp" || rc=$?

    if [[ -n "${FORGE_AFTER_VM_HOOK:-}" ]]; then
        "${FORGE_AFTER_VM_HOOK}" "${host_fwd_port}" || rc=$?
    fi

    kill "${http_pid}" 2>/dev/null || true
    kill -TERM "${qemu_pid}" 2>/dev/null || true
    wait "${http_pid}" 2>/dev/null || true
    wait "${qemu_pid}" 2>/dev/null || true
    return "${rc}"
}

forge_select_freebsd_tarball_arch() {
    local freebsd_dir="$1"
    local explicit_arch="${2:-}"
    local dist_dir="${FORGE_FREEBSD_DIST_DIR:-${freebsd_dir}/dist}"
    if [[ -n "${explicit_arch}" ]]; then
        forge_normalize_arch "${explicit_arch}"
        return 0
    fi
    if ls "${dist_dir}"/openemr-*-freebsd-amd64.tar.gz >/dev/null 2>&1; then
        printf "amd64\n"
        return 0
    fi
    if ls "${dist_dir}"/openemr-*-freebsd-arm64.tar.gz >/dev/null 2>&1; then
        printf "arm64\n"
        return 0
    fi
    forge_normalize_arch "$(uname -m)"
}

forge_freebsd_vm_runner_cli() {
    local mode="$1"
    local freebsd_dir="$2"
    shift 2

    local port="8080"
    [[ "${mode}" == "apache_fpm" ]] && port="8081"
    local freebsd_ver="${FREEBSD_VERSION:-15.1}"
    local mem_gb="8"
    local cpus="4"
    local arch_arg=""
    local fresh="0"

    while [[ $# -gt 0 ]]; do
        case "$1" in
            -p|--port) port="$2"; shift 2 ;;
            -v|--version) freebsd_ver="$2"; shift 2 ;;
            -m|--memory) mem_gb="$2"; shift 2 ;;
            -c|--cpus) cpus="$2"; shift 2 ;;
            --arch) arch_arg="$2"; shift 2 ;;
            --fresh) fresh="1"; shift ;;
            --debug) shift ;;
            -h|--help) printf "Usage: %s [-p port] [-v version] [-m mem_gb] [-c cpus] [--arch amd64|arm64] [--fresh]\n" "$0"; return 0 ;;
            *) forge_log_error "Unknown option: $1"; return 1 ;;
        esac
    done

    local guest_arch repo_root work_dir
    guest_arch="$(forge_select_freebsd_tarball_arch "${freebsd_dir}" "${arch_arg}")"
    repo_root="$(forge_repo_root)"
    work_dir="$(mktemp -d "${TMPDIR:-/tmp}/forge-fbsd-vm.XXXXXX")"
    mkdir -p "${work_dir}/shared"

    local dist_dir="${FORGE_FREEBSD_DIST_DIR:-${freebsd_dir}/dist}"
    local tarball
    tarball="$(find "${dist_dir}" -maxdepth 1 -type f -name "openemr-*-freebsd-${guest_arch}.tar.gz" 2>/dev/null | sort | head -1)"
    if [[ -z "${tarball}" ]]; then
        rm -rf "${work_dir}"
        forge_log_error "No FreeBSD (${guest_arch}) distribution tarball found in ${freebsd_dir}/dist"
        return 1
    fi

    local disk_img
    disk_img="$(forge_prepare_freebsd_vm_disk "${freebsd_dir}" "${freebsd_ver}" "${guest_arch}" "${work_dir}" "${fresh}")"

    local http_serve_port
    http_serve_port="${FORGE_VM_HTTP_START_PORT:-18080}"
    local guest_script="${work_dir}/guest.sh"
    local guest_port="80"
    local marker="FORGE_VM_READY"
    local keep_alive="1"

    if [[ "${mode}" == "builtin" ]]; then
        guest_port="8080"
        cp -f "${tarball}" "${work_dir}/shared/dist.tar.gz"
        cp -f "${freebsd_dir}/router.php" "${work_dir}/shared/router.php"
        cp -f "${freebsd_dir}/php.ini" "${work_dir}/shared/php.ini"
        tar -czf "${work_dir}/shared/src.tar.gz" -C "${repo_root}/src" .
        forge_render_template "${repo_root}/config/freebsd-guest/run-builtin.txt" "${guest_script}" "__HOST_HTTP__" "http://10.0.2.2:${http_serve_port}"
    elif [[ "${mode}" == "verify" ]]; then
        marker="FORGE_VERIFY_DONE"
        keep_alive="0"
        mkdir -p "${work_dir}/bundle"
        tar -xzf "${tarball}" -C "${work_dir}/bundle" --strip-components=1
        cp -R "${freebsd_dir}/apache_cgi" "${work_dir}/bundle/apache_cgi"
        cp -R "${repo_root}/scripts" "${work_dir}/bundle/scripts"
        cp -R "${repo_root}/src" "${work_dir}/bundle/src"
        cp -R "${repo_root}/bin" "${work_dir}/bundle/bin"
        cp -R "${repo_root}/config" "${work_dir}/bundle/config"
        tar -czf "${work_dir}/shared/bundle.tar.gz" -C "${work_dir}/bundle" .
        forge_render_template "${repo_root}/config/freebsd-guest/verify-apache.txt" "${guest_script}" "__HOST_HTTP__" "http://10.0.2.2:${http_serve_port}"
    else
        mkdir -p "${work_dir}/bundle"
        tar -xzf "${tarball}" -C "${work_dir}/bundle" --strip-components=1
        cp -R "${freebsd_dir}/${mode}" "${work_dir}/bundle/${mode}"
        cp -R "${repo_root}/scripts" "${work_dir}/bundle/scripts"
        cp -R "${repo_root}/src" "${work_dir}/bundle/src"
        cp -R "${repo_root}/bin" "${work_dir}/bundle/bin"
        cp -R "${repo_root}/config" "${work_dir}/bundle/config"
        tar -czf "${work_dir}/shared/bundle.tar.gz" -C "${work_dir}/bundle" .
        forge_render_template "${repo_root}/config/freebsd-guest/run-apache.txt" "${guest_script}" "__HOST_HTTP__" "http://10.0.2.2:${http_serve_port}" "__APACHE_SUBDIR__" "${mode}"
    fi

    local rc=0
    FORGE_VM_HTTP_START_PORT="${http_serve_port}" forge_boot_and_run_freebsd_vm "${guest_arch}" "${disk_img}" "${work_dir}/shared" "${guest_script}" "${port}" "${guest_port}" "${marker}" "${keep_alive}" "${mem_gb}" "${cpus}" || rc=$?
    rm -rf "${work_dir}"
    return "${rc}"
}

forge_freebsd_vm_build_cli() {
    local freebsd_dir="$1"
    shift
    local openemr_tag="${OPENEMR_VERSION:-v8_6_0}"
    local freebsd_ver="${FREEBSD_VERSION:-15.1}"
    local php_ver="${PHP_VERSION:-8.5}"
    local guest_arch="${FORGE_FREEBSD_ARCH:-$(uname -m)}"

    while [[ $# -gt 0 ]]; do
        case "$1" in
            --debug) shift ;;
            --arch) guest_arch="$2"; shift 2 ;;
            -h|--help) printf "Usage: build-freebsd.sh [openemr_tag] [freebsd_ver] [php_ver] [--arch amd64|arm64]\n"; return 0 ;;
            v[0-9]*|[0-9]*_*_*) openemr_tag="$1"; shift ;;
            1[45].[0-9]*) freebsd_ver="$1"; shift ;;
            8.[0-9]*) php_ver="$1"; shift ;;
            *) forge_log_error "Unknown argument for build-freebsd.sh: $1"; return 1 ;;
        esac
    done

    local norm_arch repo_root work_dir
    norm_arch="$(forge_normalize_arch "${guest_arch}")"
    repo_root="$(forge_repo_root)"

    local dist_dir="${FORGE_FREEBSD_DIST_DIR:-${freebsd_dir}/dist}"
    local copy_root_dir="${FORGE_COPY_ROOT_DIR:-${repo_root}}"
    local guest_builder="${FORGE_GUEST_BUILDER_SCRIPT:-${repo_root}/scripts/lib/build_freebsd_guest.sh}"
    if [[ "${FORGE_UNAME_S:-$(uname)}" == "FreeBSD" ]]; then
        bash "${guest_builder}" --tag "${openemr_tag}" --php "${php_ver}" --arch "${norm_arch}" --output-dir "${dist_dir}"
        return 0
    fi

    work_dir="$(mktemp -d "${TMPDIR:-/tmp}/forge-fbsd-build.XXXXXX")"
    mkdir -p "${work_dir}/shared" "${dist_dir}"

    local disk_img http_serve_port
    disk_img="$(forge_prepare_freebsd_vm_disk "${freebsd_dir}" "${freebsd_ver}" "${norm_arch}" "${work_dir}" "0")"
    http_serve_port="$(forge_find_free_port "${FORGE_VM_HTTP_START_PORT:-18080}")"

    tar -czf "${work_dir}/shared/repo.tar.gz" -C "${repo_root}" scripts src bin config
    local guest_script="${work_dir}/guest-build.sh"
    printf "#!/usr/local/bin/bash\nset -euo pipefail\ntrap 'echo FORGE_GUEST_FAILED' ERR\nmkdir -p /forge /out\nfetch -o /forge/repo.tar.gz http://10.0.2.2:%s/repo.tar.gz\ntar -xzf /forge/repo.tar.gz -C /forge\n/usr/local/bin/bash /forge/scripts/lib/build_freebsd_guest.sh --tag %s --php %s --arch %s --output-dir /out\nnohup python3 -m http.server 8080 --directory /out >/tmp/out-http.log 2>&1 &\nsleep 2\necho FORGE_BUILD_READY\n" "${http_serve_port}" "${openemr_tag}" "${php_ver}" "${norm_arch}" > "${guest_script}"

    local artifact_port
    artifact_port="$(forge_find_free_port "${FORGE_VM_ARTIFACT_PORT:-18888}")"

    FORGE_PULL_DIR="${dist_dir}" FORGE_PULL_TAG="${openemr_tag}" FORGE_PULL_ARCH="${norm_arch}" FORGE_PULL_ROOT="${copy_root_dir}"
    export FORGE_PULL_DIR FORGE_PULL_TAG FORGE_PULL_ARCH FORGE_PULL_ROOT

    local rc=0
    FORGE_VM_HTTP_START_PORT="${http_serve_port}" FORGE_AFTER_VM_HOOK="forge_pull_vm_build_artifacts" forge_boot_and_run_freebsd_vm "${norm_arch}" "${disk_img}" "${work_dir}/shared" "${guest_script}" "${artifact_port}" "8080" "FORGE_BUILD_READY" "0" "8" "4" || rc=$?
    rm -rf "${work_dir}"
    return "${rc}"
}

# shellcheck disable=SC2329
forge_pull_vm_build_artifacts() {
    local fwd_port="$1"
    local curl_bin="${FORGE_CURL_BIN:-curl}"
    local fname
    for fname in "openemr-${FORGE_PULL_TAG}-freebsd-${FORGE_PULL_ARCH}.tar.gz" "openemr-${FORGE_PULL_TAG}.phar" "php-cli-${FORGE_PULL_TAG}-freebsd-${FORGE_PULL_ARCH}" "php-cgi-${FORGE_PULL_TAG}-freebsd-${FORGE_PULL_ARCH}" "php-fpm-${FORGE_PULL_TAG}-freebsd-${FORGE_PULL_ARCH}"; do
        "${curl_bin}" -fsSL -o "${FORGE_PULL_DIR}/${fname}" "http://127.0.0.1:${fwd_port}/${fname}"
        [[ "${fname}" == php-* ]] && chmod +x "${FORGE_PULL_DIR}/${fname}"
        cp -f "${FORGE_PULL_DIR}/${fname}" "${FORGE_PULL_ROOT}/${fname}"
    done
}
