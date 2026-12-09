#!/usr/bin/env bash
# Runs ShellCheck, PHPUnit (PCOV), BATS (kcov), and enforces 100.0% line coverage.

set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "${REPO_ROOT}"

PHP_TEST_BIN="${FORGE_COVERAGE_PHP_BIN:-php}"

if ! command -v kcov >/dev/null 2>&1; then
    echo "ERROR: kcov is required (install via 'brew install kcov' on macOS or build kcov v43 on Linux)" >&2
    exit 1
fi

if ! "${PHP_TEST_BIN}" -r 'exit(extension_loaded("pcov") ? 0 : 1);'; then
    echo "ERROR: PHP pcov extension is required (install via 'pecl install pcov' or setup-php coverage: pcov)" >&2
    exit 1
fi

echo "==> Step 1/4: Running ShellCheck on all tracked shell scripts..."
SHELL_FILES=()
while IFS= read -r sh_file; do
    [[ -n "${sh_file}" ]] && SHELL_FILES+=("${sh_file}")
done < <(git ls-files '*.sh')
shellcheck -x -P "${REPO_ROOT}" "${SHELL_FILES[@]}"

echo "==> Step 2/4: Installing Composer dev dependencies..."
"${PHP_TEST_BIN}" "$(command -v composer)" install --no-interaction --prefer-dist --quiet

rm -rf "${REPO_ROOT}/build/coverage"
mkdir -p "${REPO_ROOT}/build/coverage"

echo "==> Step 3/4: Running PHPUnit with PCOV..."
FORGE_PHP_BIN="${PHP_TEST_BIN}" "${PHP_TEST_BIN}" \
    -d pcov.enabled=1 \
    -d pcov.directory="${REPO_ROOT}" \
    -d phar.readonly=0 \
    vendor/bin/phpunit \
    --coverage-clover "${REPO_ROOT}/build/coverage/php-clover.xml"

echo "==> Step 4/4: Running BATS under kcov..."
ulimit -n 4096 2>/dev/null || true

BASH_MODERN="$(command -v bash)"
if [[ -x /opt/homebrew/bin/bash ]]; then
    BASH_MODERN="/opt/homebrew/bin/bash"
    export PATH="/opt/homebrew/bin:${PATH}"
fi

BATS_LAUNCHER="${REPO_ROOT}/build/coverage/run-bats-kcov.sh"
printf "#!%s\nexec %s %s \"\$@\"\n" "${BASH_MODERN}" "${BASH_MODERN}" "$(command -v bats)" > "${BATS_LAUNCHER}"
chmod +x "${BATS_LAUNCHER}"

INCLUDE_PATHS="${REPO_ROOT}/scripts/lib,${REPO_ROOT}/mac_os,${REPO_ROOT}/linux_amd64,${REPO_ROOT}/linux_arm64,${REPO_ROOT}/freebsd"
EXCLUDE_PATHS="${REPO_ROOT}/tests,${REPO_ROOT}/vendor,${REPO_ROOT}/build"

FORGE_PHP_BIN="${PHP_TEST_BIN}" kcov \
    --bash-parser="${BASH_MODERN}" \
    --bash-handle-sh-invocation \
    --bash-dont-parse-binary-dir \
    --include-path="${INCLUDE_PATHS}" \
    --exclude-path="${EXCLUDE_PATHS}" \
    "${REPO_ROOT}/build/coverage/kcov" \
    "${BATS_LAUNCHER}" "${REPO_ROOT}/tests/bats"

COBERTURA_XML="$(find "${REPO_ROOT}/build/coverage/kcov" \( -name 'cobertura.xml' -o -name 'cov.xml' \) | sort | head -1)"
if [[ -z "${COBERTURA_XML}" ]]; then
    echo "ERROR: kcov did not produce a cobertura.xml file" >&2
    ls -laR "${REPO_ROOT}/build/coverage/kcov" >&2 || true
    exit 1
fi

echo "==> Enforcing 100.0% line coverage across all PHP and Bash files..."
"${PHP_TEST_BIN}" -d phar.readonly=0 "${REPO_ROOT}/bin/forge.php" assert-coverage \
    --repo-root "${REPO_ROOT}" \
    --php-clover "${REPO_ROOT}/build/coverage/php-clover.xml" \
    --bash-cobertura "${COBERTURA_XML}"
