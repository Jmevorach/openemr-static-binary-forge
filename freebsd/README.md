# FreeBSD Build Guide

Complete guide for building and running OpenEMR on FreeBSD using QEMU on macOS.

## Table of Contents

- [Pre-built Binaries](#pre-built-binaries)
- [Overview](#overview)
- [Quick Start](#quick-start)
- [Requirements](#requirements)
- [Running OpenEMR in FreeBSD VM](#running-openemr-in-freebsd-vm)
- [Running OpenEMR with Apache in FreeBSD VM](#running-openemr-with-apache-in-freebsd-vm)
- [Running OpenEMR with Apache + FPM in FreeBSD VM](#running-openemr-with-apache--fpm-in-freebsd-vm)
- [Building OpenEMR for FreeBSD](#building-openemr-for-freebsd)
- [Project Structure](#project-structure)
- [Running on Apache (FreeBSD)](#running-on-apache-freebsd)
- [Architecture](#architecture)
- [Performance Tips](#performance-tips)
- [Troubleshooting](#troubleshooting)
- [Building Directly on FreeBSD](#building-directly-on-freebsd)
- [Alternative: Linux Binaries on FreeBSD](#alternative-linux-binaries-on-freebsd)
- [Native FreeBSD Usage](#running-on-native-freebsd)
- [References](#references)
- [Support](#support)

<div align="center">

<img src="../images/freebsd.gif" alt="Animated GIF of the FreeBSD Build Process (5x speedup)" width="500">

*Animated GIF of the FreeBSD Build Process (5x speedup)*

<img src="../images/running_freebsd_with_qemu_on_mac_os.png" alt="Terminal Output of Running FreeBSD on MacOS Using QEMU as Part of the Build Script" width="500">

*Terminal Output of Running FreeBSD on MacOS Using QEMU as Part of the Build Script*

<img src="../images/openemr_freebsd_vm_runner_startup.png" alt="OpenEMR FreeBSD VM Runner Starting Up" width="500">

*Starting up the OpenEMR FreeBSD VM Runner with `./run-freebsd-vm.sh`*

<img src="../images/serving_openemr_static_binary_freebsd.png" alt="Serving OpenEMR Using a Native FreeBSD Binary Running on FreeBSD Running on QEMU on macOS" width="500">

*Serving OpenEMR Using a Native FreeBSD Binary Running on FreeBSD Running on QEMU on macOS*

<img src="../images/successful_build_outputs_freebsd.png" alt="Files Produced by a FreeBSD Build" width="500">

*Files Produced by a FreeBSD Build*

</div>

## Pre-built Binaries

If you prefer not to build from source, you can download pre-built binaries from the [releases page](https://github.com/Jmevorach/openemr-static-binary-forge/releases/tag/freebsd15.1-php85-openemr-v8_4_1-arm64-10212026).

**Latest Release**: [freebsd15.1-php85-openemr-v8_4_1-arm64-10212026](https://github.com/Jmevorach/openemr-static-binary-forge/releases/tag/freebsd15.1-php85-openemr-v8_4_1-arm64-10212026)

**To use a pre-built binary on macOS:**
1. Download the release tarball (`amd64` from automated GitHub Actions releases, or `arm64` from local Apple Silicon builds) to `freebsd/dist/`
2. Run `./run-freebsd-vm.sh` in the `freebsd` directory (auto-detects `amd64` vs `arm64` from `dist/`, or pass `--arch amd64` / `--arch arm64` explicitly)

**To use a pre-built binary on FreeBSD (`amd64`):**
1. Extract the tarball on your FreeBSD 15.1 system
2. Copy the `run-web-server.sh` script to the extracted directory (or run `./openemr` directly)
3. Run `./run-web-server.sh`

**Note**: Official pre-built FreeBSD releases are built and verified automatically in GitHub Actions for **`amd64` (`x86_64`)** inside a KVM-accelerated FreeBSD 15.1 VM (`vmactions/freebsd-vm` running `scripts/lib/build_freebsd_guest.sh`), including `gd`, `ldap`, `redis`, and `imagick` extensions plus bundled shared libraries in `lib/`. Local macOS QEMU builds via `./build-freebsd.sh` default to your host architecture (`arm64` on Apple Silicon, `amd64` on Intel) or accept `--arch amd64|arm64`.

## Overview

The FreeBSD workflow consists of these scripts:

| Script | Use Case | Description |
|--------|----------|-------------|
| `build-freebsd.sh` | macOS | Builds OpenEMR binaries using QEMU VM |
| `run-freebsd-vm.sh` | **macOS** | Runs OpenEMR in a FreeBSD VM (built-in server) |
| `run-freebsd-apache.sh` | **macOS** | Runs OpenEMR with Apache in a FreeBSD VM (CGI) |
| `run-freebsd-fpm.sh` | **macOS** | Runs OpenEMR with Apache in a FreeBSD VM (FPM) |
| `run-web-server.sh` | **Native FreeBSD** | Runs OpenEMR directly on FreeBSD systems |
| `apache_cgi/` | **Native FreeBSD** | Apache integration via CGI |
| `apache_fpm/` | **Native FreeBSD** | Apache integration via PHP-FPM (Recommended) |

**Note**: All scripts and configuration files have been verified on FreeBSD 15.1.

**If you're on macOS**, use `run-freebsd-vm.sh` for a quick test with the built-in PHP server, or `run-freebsd-apache.sh` for a more realistic setup with Apache HTTP Server.

**If you're on native FreeBSD**, copy the distribution tarball to your FreeBSD system and use `run-web-server.sh` (built-in server) or the `apache_cgi/` or `apache_fpm/` folders for a production-like setup.

### Build Artifacts

The build produces:

| Artifact | Description                                                                 |
|----------|-----------------------------------------------------------------------------|
| `openemr-v8_4_1-freebsd-arm64.tar.gz` | Complete distribution package (see picture above for uncompressed contents) |
| `openemr-v8_4_1.phar` | OpenEMR PHAR archive |
| `php-cli-v8_4_1-freebsd-arm64` | Native PHP CLI binary for FreeBSD |
| `php-cgi-v8_4_1-freebsd-arm64` | Native PHP CGI binary for FreeBSD |
| `php-fpm-v8_4_1-freebsd-arm64` | Native PHP-FPM binary for FreeBSD |

## Quick Start

### Option 1: Run Pre-built Binaries

If you already have the build artifacts:

```bash
cd freebsd
./run-freebsd-vm.sh -p 8080
```

Then open http://localhost:8080 in your browser.

### Option 2: Build From Scratch

```bash
cd freebsd

# Build the binaries
./build-freebsd.sh v8_4_1

# Run OpenEMR in FreeBSD VM
./run-freebsd-vm.sh -p 8080
```

## Requirements

### System Requirements
- **macOS** (Darwin) - Apple Silicon (M1/M2/M3/M4/M5) or Intel
- **Primary Testbed**: M5 MacBook Pro (32GB RAM, 1TB Disk)
- **Disk Space**: At least 50GB free
- **RAM**: Minimum 8GB (16GB+ recommended)
- **Internet connection**

### Required Tools

```bash
# Install QEMU and expect
brew install qemu expect

# Install Git (if not already installed)
xcode-select --install
```

## Running OpenEMR in FreeBSD VM

The `run-freebsd-vm.sh` script boots a FreeBSD VM and runs OpenEMR inside it, accessible from your Mac's browser.

### Usage

```bash
./run-freebsd-vm.sh [options]
```

### Options

| Option | Description | Default |
|--------|-------------|---------|
| `-p, --port PORT` | Port to access OpenEMR | 8080 |
| `-v, --version VER` | FreeBSD version | 15.1 |
| `-m, --memory MEM` | VM memory in GB | 4 |
| `-c, --cpus CPUS` | Number of CPU cores | 2 |
| `-h, --help` | Show help | - |

### Examples

```bash
# Default: port 8080, FreeBSD 15.1
./run-freebsd-vm.sh

# Custom port
./run-freebsd-vm.sh -p 9000

# Different FreeBSD version
./run-freebsd-vm.sh -v 14.2 -p 8888

# More resources for better performance
./run-freebsd-vm.sh -m 8 -c 4

# Fresh VM is downloaded every time
# This is the same for the build script
# This was found to make building and testing more reliable in testing
```

### What Happens

1. **Downloads FreeBSD VM image** 
2. **Boots the VM** (with QEMU)
3. **Copies artifacts** into the VM via a Python HTTP server
4. **Extracts OpenEMR** from the PHAR archive
5. **Starts the web server** accessible at `localhost:<port>`

### Accessing OpenEMR

Once the VM starts:

```
╔══════════════════════════════════════════════════════════════════════════╗
║           OpenEMR FreeBSD VM Runner for macOS                            ║
╚══════════════════════════════════════════════════════════════════════════╝

Starting OpenEMR server in VM...

==========================================

OpenEMR is now available at:
  http://localhost:8080

==========================================
```

Open your browser and go to `http://localhost:8080`.

### Stopping the VM

Press `Ctrl+C` to stop the VM. The script automatically cleans up temporary files.

## Running OpenEMR with Apache in FreeBSD VM

The `run-freebsd-apache.sh` script provides a full web server environment by installing Apache inside the FreeBSD VM and configuring it to use the static PHP CGI binary. This is the most accurate way to test OpenEMR on FreeBSD from macOS.

### Usage

```bash
./run-freebsd-apache.sh [options]
```

### Options

| Option | Description | Default |
|--------|-------------|---------|
| `-p, --port PORT` | Host port to access OpenEMR | 8080 |
| `-v, --version VER` | FreeBSD version | 15.1 |
| `-m, --memory MEM` | VM memory in GB | 8 |
| `-c, --cpus CPUS` | Number of CPU cores | 4 |
| `--debug` | Enable debug logging | false |

### Key Features
- **Automated Setup**: Installs Apache, handles library dependencies (including OpenSSL version mapping), and sets up the CGI wrapper automatically.
- **Correct Permissions**: Automatically configures `www:www` ownership and `777/666` permissions for the OpenEMR installer.
- **Production-Like**: Mimics a real-world FreeBSD Apache deployment.

## Running OpenEMR with Apache + FPM in FreeBSD VM

The `run-freebsd-fpm.sh` script provides the most advanced and performance-oriented setup for FreeBSD. It installs Apache and configures it to use the static PHP-FPM binary.

### Usage

```bash
./run-freebsd-fpm.sh [options]
```

### Options

| Option | Description | Default |
|--------|-------------|---------|
| `-p, --port PORT` | Host port to access OpenEMR | 8081 |
| `-v, --version VER` | FreeBSD version | 15.1 |
| `-m, --memory MEM` | VM memory in GB | 8 |
| `-c, --cpus CPUS` | Number of CPU cores | 4 |
| `--debug` | Enable debug logging | false |

### Key Features
- **Modern Architecture**: Uses PHP-FPM for better performance and process management.
- **Automated Verification**: Runs a component test script inside the VM to ensure everything is configured correctly.
- **Realistic Environment**: Provides the closest experience to a production FreeBSD deployment using the static binaries.

## Building OpenEMR for FreeBSD

The `build-freebsd.sh` script compiles OpenEMR and PHP from source inside a FreeBSD VM.

### Usage

```bash
./build-freebsd.sh [openemr_version] [freebsd_version] [php_version]
```

### Arguments

| Argument | Description | Default |
|----------|-------------|---------|
| `openemr_version` | OpenEMR tag to build | v8_4_1 |
| `freebsd_version` | FreeBSD version | 15.1 |
| `php_version` | PHP version to build | 8.5 (current patch, 8.5.12) |

### Examples

```bash
# Build with defaults
./build-freebsd.sh

# Specific OpenEMR version
./build-freebsd.sh v8_4_1

# Specific FreeBSD and PHP versions
./build-freebsd.sh v8_4_1 15.1 8.5
```

### Build Process

1. **Downloads FreeBSD VM image** (if not cached)
2. **Boots FreeBSD VM** with QEMU
3. **Installs build dependencies** (pkg, git, composer, etc.)
4. **Clones OpenEMR** from GitHub
5. **Builds static PHP** from source with all required extensions
6. **Creates PHAR archive** from OpenEMR source
7. **Creates distribution package**
8. **Copies artifacts** to `dist/` directory

### PHP Extensions

The static PHP binary includes all extensions required by OpenEMR:

- bcmath, calendar, ctype, curl, dom, exif, fileinfo, filter
- ftp, gd, gettext, hash, iconv, intl, json, ldap
- libxml, mbstring, mysqli, mysqlnd, opcache, openssl
- pcntl, pdo, pdo_mysql, pdo_sqlite, phar, posix
- session, simplexml, soap, sockets, sodium, sqlite3
- tokenizer, xml, xmlreader, xmlwriter, xsl, zip, zlib

## Project Structure

```
freebsd/
├── build-freebsd.sh           # FreeBSD build script (uses QEMU)
├── run-freebsd-vm.sh          # Run OpenEMR in FreeBSD VM (built-in server)
├── run-freebsd-apache.sh      # Run OpenEMR with Apache in FreeBSD VM (CGI)
├── run-freebsd-fpm.sh         # Run OpenEMR with Apache + FPM in FreeBSD VM
├── run-web-server.sh          # Web server for native FreeBSD
├── router.php                 # Router script for PHP built-in server
├── php.ini                    # PHP configuration
├── verify-apache-setup.sh     # Apache setup verification script
├── apache_cgi/                # Apache integration via CGI
│   ├── httpd-openemr.conf     # VirtualHost template
│   ├── php-wrapper.sh         # PHP CGI wrapper script
│   ├── setup-apache-config.sh # Automated setup script
│   ├── test-cgi-setup.sh      # Verification script
│   ├── benchmark.sh           # Performance benchmarking script
│   ├── extract-openemr.sh     # OpenEMR extraction script
│   └── README.md              # Detailed instructions
├── apache_fpm/                # Apache integration via FPM
│   ├── httpd-openemr.conf     # VirtualHost template
│   ├── php-fpm.conf           # FPM configuration
│   ├── run-fpm.sh             # FPM launcher
│   ├── setup-apache-config.sh # Automated setup script
│   ├── test-fpm-setup.sh      # Verification script
│   ├── benchmark.sh           # Performance benchmarking script
│   ├── extract-openemr.sh     # OpenEMR extraction script
│   └── README.md              # Detailed instructions
└── README.md                  # This file
```

## Running on Apache (FreeBSD)

We provide two ways to run OpenEMR with Apache on FreeBSD:

### 1. Using PHP CGI (Classic)

The `apache_cgi/` directory contains configuration for running OpenEMR using the static PHP CGI binary.

1.  **Extract OpenEMR**:
    ```bash
    cd freebsd/apache_cgi
    ./extract-openemr.sh
    ```
2.  **Configure Apache**:
    ```bash
    sudo ./setup-apache-config.sh
    ```
3.  **Start Apache**:
    ```bash
    sudo sysrc apache24_enable=YES
    sudo service apache24 start
    ```

See [freebsd/apache_cgi/README.md](apache_cgi/README.md) for more details.

### 2. Using PHP-FPM (Recommended)

The `apache_fpm/` directory contains configuration for running OpenEMR using the static PHP FPM binary. This is generally faster and more production-like.

1.  **Extract OpenEMR**:
    ```bash
    cd freebsd/apache_fpm
    ./extract-openemr.sh
    ```
2.  **Configure Apache**:
    ```bash
    sudo ./setup-apache-config.sh
    ```
3.  **Start PHP-FPM**:
    ```bash
    ./run-fpm.sh
    ```
4.  **Start Apache**:
    ```bash
    sudo sysrc apache24_enable=YES
    sudo service apache24 start
    ```

See [freebsd/apache_fpm/README.md](apache_fpm/README.md) for more details.

## Architecture

### How the VM Runner Works

```
┌──────────────────────────────────────────────────────────────────┐
│                         macOS Host                               │
│                                                                  │
│   ┌──────────────────┐         ┌──────────────────────────────┐  │
│   │ run-freebsd-vm.sh│         │      Web Browser             │  │
│   │                  │         │                              │  │
│   │ - Downloads VM   │         │  http://localhost:8080       │  │
│   │ - Boots QEMU     │         │         ▲                    │  │
│   │ - Port forwards  │         │         │                    │  │
│   └────────┬─────────┘         └─────────┼────────────────────┘  │
│            │                             │                       │
│            │                     Port Forwarding                 │
│            │                     (hostfwd=tcp::8080-:80)         │
│            ▼                             │                       │
│   ┌────────────────────────────────────────────────────────────┐ │
│   │                    QEMU Virtual Machine                    │ │
│   │  ┌──────────────────────────────────────────────────────┐  │ │
│   │  │                   FreeBSD Guest                      │  │ │
│   │  │                                                      │  │ │
│   │  │  ┌─────────────┐    ┌────────────────────────────┐   │  │ │
│   │  │  │ Static PHP  │───▶│     OpenEMR Web Server     │   │  │ │
│   │  │  │   Binary    │    │      (port 80)             │   │  │ │
│   │  │  └─────────────┘    └────────────────────────────┘   │  │ │
│   │  │                                                      │  │ │
│   │  │  /mnt/shared (9p)   /build/openemr (extracted)       │  │ │
│   │  └──────────────────────────────────────────────────────┘  │ │
│   └────────────────────────────────────────────────────────────┘ │
└──────────────────────────────────────────────────────────────────┘
```

### Key Components

1. **QEMU with HVF acceleration** - Near-native performance on macOS
2. **virtio-9p** - Shared filesystem between host and VM
3. **Port forwarding** - `hostfwd=tcp::8080-:80` maps host:8080 → VM:80
4. **Static PHP** - Self-contained PHP binary with all extensions
5. **PHAR archive** - Complete OpenEMR packaged as single file

## Performance Tips

### VM Configuration

For better performance, increase VM resources:

```bash
./run-freebsd-vm.sh -m 8 -c 4 -p 8080
```

### First Run

The first run is slower because:
- VM image download (~2GB)
- PHAR extraction (~280MB → ~500MB)

Subsequent runs are faster as the VM image is cached.

### Apple Silicon vs Intel

Apple Silicon Macs have better QEMU performance due to HVF optimization.

## Troubleshooting

### QEMU Not Found

```bash
brew install qemu
```

### Expect Not Found

```bash
brew install expect
```

### Port Already in Use

```bash
# Use a different port
./run-freebsd-vm.sh -p 9000
```

### VM Won't Boot

Try downloading a fresh image:

```bash
./run-freebsd-vm.sh --fresh
```

### Slow Performance

- Increase memory: `-m 8`
- Increase CPUs: `-c 4`
- Close other applications

### Can't Access OpenEMR

1. Wait for "Server is ready!" or "SUCCESS: OpenEMR is now running" message.
2. Check the port in the output (default is 8080).
3. Try `http://127.0.0.1:<port>` instead of `localhost`.

### Package Management (pkg) Errors

If you see `database disk image is malformed` or sqlite errors during the build or run scripts:
- The script automatically attempts to fix this by running `rm -rf /var/db/pkg/*.sqlite` and bootstrapping `pkg` again.
- If it persists, try running the script with the `--fresh` (for `run-freebsd-vm.sh`) or by deleting the cached VM image.

### Shared Library Conflicts (OpenSSL)

FreeBSD 15.0 and older binaries might have conflicts between `openssl` (3.x) and `openssl111` (1.1.1).
- The `run-freebsd-apache.sh` script handles this by attempting to install both and setting `LD_LIBRARY_PATH` to `/verify/lib:/usr/local/lib`.
- If a binary fails with `Shared object "libssl.so.11" not found`, ensure `openssl111` is installed inside the VM.

### Build Artifacts Not Found

Run the build script first:

```bash
./build-freebsd.sh
```

## Building Directly on FreeBSD

If you have access to a FreeBSD system (physical or virtual), you can run the build script directly without QEMU:

1. **Extract the build script** from this repository and copy it to your FreeBSD system
2. **Run the embedded build script** (`freebsd-build.sh` is generated inside the QEMU VM, but the logic can be extracted and run natively)

The key build steps are:
```bash
# Install dependencies
pkg install -y git curl wget gmake autoconf automake libtool \
    bison re2c pkgconf libxml2 openssl sqlite3 oniguruma \
    libsodium libxslt libzip icu libpng freetype2 libjpeg-turbo \
    webp curl openldap26-client mysql84-client node24 npm-node24

# Clone OpenEMR and PHP source
git clone --depth 1 --branch v8_4_1 https://github.com/openemr/openemr.git
git clone --depth 1 --branch php-8.5 https://github.com/php/php-src.git

# Configure and build PHP with required extensions
cd php-src
./buildconf --force
./configure --disable-all --enable-cli --enable-phar ... [many flags]
gmake -j$(sysctl -n hw.ncpu)

# Build OpenEMR PHAR and create distribution
```

This approach is useful if you already have FreeBSD infrastructure and want to integrate the build into existing CI/CD pipelines.

## Alternative: Linux Binaries on FreeBSD

FreeBSD includes a **Linux compatibility layer** (`linuxulator`) that can run Linux binaries. If you have Linux builds of OpenEMR (from the `linux*/` directories in this repository), you may be able to run them on FreeBSD:

```bash
# Enable Linux compatibility
kldload linux64
sysrc linux_enable="YES"
pkg install linux_base-c7

# Run Linux binary (may work depending on binary type)
./openemr-linux-x86_64
```

**Note:** This approach has limitations:
- Not all Linux binaries work perfectly under the compatibility layer
- Performance may vary
- Native FreeBSD binaries (built using this guide) are recommended for production use

The native FreeBSD build produces binaries that are optimized for FreeBSD and don't require the Linux compatibility layer.

## Running on Native FreeBSD

If you're running **on an actual FreeBSD system** (not via QEMU on macOS), use the `run-web-server.sh` script:

```bash
# Transfer the distribution tarball to your FreeBSD system
scp dist/openemr-v8_4_1-freebsd-arm64.tar.gz user@freebsd-server:/home/user/

# On the FreeBSD system:
tar -xzf openemr-v8_4_1-freebsd-arm64.tar.gz
cd openemr-v8_4_1-freebsd-arm64

# Option 1: Use the included run script
./run-web-server.sh 8080

# Option 2: Run directly with the launcher
./openemr --help
export LD_LIBRARY_PATH="$(pwd)/lib:$LD_LIBRARY_PATH"
./bin/php -S 0.0.0.0:8080 -t /path/to/extracted/openemr
```

The distribution includes:
- `bin/php`, `bin/php-cgi`, `bin/php-fpm` - PHP 8.5 binaries (CLI, CGI, FPM)
- `openemr.phar` - OpenEMR application archive
- `lib/` - Bundled shared libraries (libiconv, libxml2, libssl, etc.)
- `openemr` - Launcher script that sets `LD_LIBRARY_PATH` automatically

## References

- [FreeBSD QEMU Wiki](https://wiki.freebsd.org/arm64/QEMU)
- [QEMU Documentation](https://www.qemu.org/docs/master/)
- [OpenEMR GitHub](https://github.com/openemr/openemr)
- [FreeBSD Downloads](https://download.freebsd.org/releases/VM-IMAGES/)

## Support

- **Build issues**: Open an issue in this repository
- **OpenEMR issues**: [OpenEMR project](https://github.com/openemr/openemr)
- **QEMU/FreeBSD issues**: Respective documentation
