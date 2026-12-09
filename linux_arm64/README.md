# Linux (arm64) Build Guide

Complete guide for building OpenEMR static binaries for Linux arm64 using Docker and Static PHP CLI (SPC).

## Table of Contents

- [Pre-built Binaries](#pre-built-binaries)
- [Requirements](#requirements)
- [Quick Start](#quick-start)
- [Run OpenEMR](#3-run-openemr)
  - [Using the Binary](#using-the-binary)
- [PHP Configuration (php.ini)](#php-configuration-phpini)
- [Project Structure](#project-structure)
- [How It Works](#how-it-works)
- [Troubleshooting](#troubleshooting)
- [PHP Extensions Included](#php-extensions-included)
- [References](#references)
- [Support](#support)

<div align="center">

<img src="../images/linuxarm64.gif" alt="Animated GIF of the Linux (arm64) Build Process (5x speedup)" width="500">

*Animated GIF of the Linux (arm64) Build Process (5x speedup)*

<img src="../images/serving_openemr_static_binary_arm64.png" alt="OpenEMR being served out of a static binary on a Linux ARM64 Based Container" width="500">

*Serving OpenEMR Using a Static Binary on a Linux ARM64 Based Container*

<img src="../images/successful_build_outputs_arm64.png" alt="Files produced by a arm64 build" width="500">

*Files Produced by an arm64 Build*

</div>

## Pre-built Binaries

If you prefer not to build from source, you can download pre-built binaries from the [releases page](https://github.com/Jmevorach/openemr-static-binary-forge/releases/tag/linux_arm64-php85-openemr-v8_4_1-arm64-10212026).

**Latest Release**: [linux_arm64-php85-openemr-v8_4_1-arm64-10212026](https://github.com/Jmevorach/openemr-static-binary-forge/releases/tag/linux_arm64-php85-openemr-v8_4_1-arm64-10212026)

**To use a pre-built binary:**
1. Download the release assets to the `linux_arm64` directory
2. Run `./run-web-server.sh` in that directory ...
3. ... Or follow the instructions in the `apache_cgi` or `apache_fpm` directory

**Note**: Official pre-built binaries are built and smoke-tested automatically in GitHub Actions on native `ubuntu-26.04-arm` (`arm64`) runners via `.github/workflows/build-and-release.yml` (defaulting to PHP 8.6 and Static PHP CLI 3.0.0). When building locally via `./build-linux.sh`, the wrapper builds inside a clean Ubuntu Docker container using `scripts/lib/build_spc.sh`.

## Requirements

### System Requirements
- Docker installed and running
- macOS, Linux, or Windows with Docker Desktop
- Internet connection for downloading dependencies during build
- ~10 GB free disk space for Docker images and build artifacts

### Required Tools
- **Docker**: Docker Desktop or Docker Engine
- **Git**: For cloning OpenEMR repository (included in Docker image)

## Quick Start

### 1. Install Docker

If you don't have Docker installed:

**macOS:**
```bash
# Download and install Docker Desktop from:
# https://docs.docker.com/desktop/install/mac-install/
```

**Linux:**
```bash
# Follow instructions for your distribution:
# https://docs.docker.com/engine/install/
```

### 2. Build the Binary

Navigate to the `linux_arm64` directory and run the build script:

```bash
cd linux_arm64
./build-linux.sh [openemr_version]
```

For example, to build OpenEMR version 8.4.1:
```bash
./build-linux.sh v8_4_1
```

If no version is specified, it defaults to `v8_4_1` with PHP 8.5 (the current 8.5 patch, 8.5.12).

**PHP Version**: You can specify a PHP version using the `PHP_VERSION` environment variable:
```bash
PHP_VERSION=8.4 ./build-linux.sh v8_4_1
```

The default PHP version is 8.5. The build script will automatically fetch the latest patch version for the specified major.minor version.

The script will:
1. Build a Docker image with all build dependencies (including PHP compiled from source)
2. Run the build process inside a Docker container
3. Output the final binary, PHP CLI/CGI/FPM binaries, and PHAR archive to the `linux_arm64/` directory
4. Also copy the binaries and PHAR to the project root for easier access

**Note**: The first build will take longer as Docker needs to download the base image, compile PHP from source, and install dependencies. Subsequent builds will be faster. The build process requires approximately 16GB of RAM allocated to Docker.

### 3. Run OpenEMR

After a successful build, the binaries and PHAR archive will be located at:
```
linux_arm64/openemr-v8_4_1-linux-arm64
linux_arm64/php-cli-v8_4_1-linux-arm64
linux_arm64/php-cgi-v8_4_1-linux-arm64
linux_arm64/php-fpm-v8_4_1-linux-arm64
linux_arm64/openemr-v8_4_1.phar
```

#### Using the Binary

The binary is a self-contained executable that includes both PHP and OpenEMR. When you run it, it will execute the OpenEMR application.

**For Web Usage:**

The easiest way to run OpenEMR as a web application is using Docker Compose with the included web server launcher:

```bash
# Run the web server launcher (defaults to port 8080)
./run-web-server.sh

# Or specify a custom port
./run-web-server.sh 8000
```

This script:
1. Verifies Docker and Docker Compose are available
2. Checks for required files (binary, PHP CLI binary, and PHAR archive)
3. Builds a Docker image containing the static binary
4. Starts the OpenEMR service using Docker Compose
5. Extracts the OpenEMR PHAR archive inside the container (web browsers need individual files)
6. Starts PHP's built-in development server
7. Makes OpenEMR accessible at `http://localhost:8080`

**For Production-style Web Server (Apache):**

Two Apache setups are available:
1. **CGI (Classic)**: Uses the `php-cgi` binary via a wrapper. See [apache_cgi/README.md](apache_cgi/README.md).
2. **FPM (Modern)**: Uses the `php-fpm` binary via `mod_proxy_fcgi`. See [apache_fpm/README.md](apache_fpm/README.md).

**Option A: Docker (Recommended for testing)**
```bash
# Run Apache with PHP CGI (port 8080)
cd linux_arm64/apache_cgi
./run-apache-docker.sh

# Or run Apache with PHP-FPM (port 8081)
cd linux_arm64/apache_fpm
./run-fpm-docker.sh
```

**Option B: Local Installation**
See the detailed instructions in [apache_cgi/README.md](apache_cgi/README.md) or [apache_fpm/README.md](apache_fpm/README.md).

This setup demonstrates running OpenEMR behind Apache using the statically compiled PHP CGI or FPM binary, which is more representative of a production environment.

**Note**: The launcher uses Docker Compose to run OpenEMR in a containerized environment with proper volume management and permissions. The PHP built-in server is suitable for development and demonstration. For production use, you should use a production web server (Apache, Nginx) configured according to [OpenEMR's documentation](https://github.com/openemr/openemr/tree/master/docker/release).

**Docker Compose Management:**
- View logs: `docker compose -f docker-compose.yml logs -f`
- Stop the service: `docker compose -f docker-compose.yml down`
- Restart: `docker compose -f docker-compose.yml restart`

### PHP Configuration (php.ini)

A `php.ini` file is included in this directory to configure PHP settings for OpenEMR. The web server launcher automatically uses this file if it's present.

**Location**: `linux_arm64/php.ini`

**Key settings included:**
- Memory limit: `1024M` (for large PHAR extraction and OpenEMR operations)
- File uploads: `50M` maximum
- Execution time: Unlimited by default (customize for production)
- Error reporting: Configured for production (errors logged, not displayed)
- Timezone: `UTC` (change to your local timezone)

**Customizing php.ini:**
1. Edit the `php.ini` file in this directory with any text editor
2. Adjust settings as needed (see comments in the file for guidance)
3. Restart the web server for changes to take effect

## Project Structure

```
linux_arm64/
├── build-linux.sh                   # Main build script
├── run-web-server.sh                # Web server launcher script (Docker Compose)
├── run-fpm.sh                       # Helper to run FPM binary
├── php.ini                          # PHP configuration file (customizable)
├── apache_cgi/                      # Apache integration via CGI
│   ├── httpd-openemr.conf           # VirtualHost template
│   ├── php-wrapper.sh               # PHP CGI wrapper script
│   ├── setup-apache-config.sh       # Automated setup script
│   ├── test-cgi-setup.sh            # Verification script
│   ├── benchmark.sh                 # Performance benchmarking script
│   ├── extract-openemr.sh           # OpenEMR extraction script
│   ├── run-apache-docker.sh         # Docker-based Apache launcher
│   ├── Dockerfile.docker            # Docker image for Apache setup
│   └── README.md                    # Detailed instructions
├── apache_fpm/                      # Apache integration via FPM
│   ├── httpd-openemr.conf           # VirtualHost template
│   ├── php-fpm.conf                 # FPM configuration
│   ├── setup-apache-config.sh       # Automated setup script
│   ├── test-fpm-setup.sh            # Verification script
│   ├── benchmark.sh                 # Performance benchmarking script
│   ├── extract-openemr.sh           # OpenEMR extraction script
│   ├── run-fpm-docker.sh            # Docker-based FPM launcher
│   ├── run-fpm.sh                   # PHP-FPM launcher script
│   ├── Dockerfile.docker            # Docker image for FPM setup
│   └── README.md                    # Detailed instructions
├── Dockerfile                       # Dockerfile for running OpenEMR web server
├── docker-compose.yml               # Docker Compose configuration
├── docker-entrypoint.sh             # Main entrypoint script for container
├── docker-entrypoint-wrapper.sh     # Wrapper script for permissions handling
├── .dockerignore                    # Files to exclude from Docker build
├── Dockerfile.build                 # Dockerfile (generated during build)
├── docker-build-internal.sh         # Internal build script (generated during build)
└── README.md                        # This file
```

## How It Works

The build process uses Docker to create a consistent build environment:

1. **Docker Image Creation**: Builds a Docker image based on Ubuntu 24.04 with all required build tools and dependencies:
   - Compiles PHP from official php.net source (with all required extensions)
   - Installs build tools (bison, re2c, flex, cmake, patchelf, etc.)
   - Installs development libraries (libicu-dev, libssl-dev, libcurl4-openssl-dev, etc.)

2. **Docker Container Build**: Runs the build process inside a Docker container:
   - Clones OpenEMR source code
   - Installs dependencies via Composer
   - Builds frontend assets
   - Creates PHAR archive
   - Builds Static PHP CLI (SPC) from source
   - Downloads PHP and extension sources
   - Builds static PHP binaries (CLI, CGI, FPM, and MicroSFX)
   - Combines PHAR with MicroSFX binary

3. **Output**: The final static binary, PHP CLI/CGI/FPM binaries, and PHAR archive are saved in the `linux_arm64/` directory and also copied to the project root

### Static Binary Details

The resulting binary uses the MicroSFX SAPI (Self-extracting Archive):
- When executed, it extracts and runs the embedded PHAR archive
- Contains both the PHP interpreter and the OpenEMR application
- Requires no external dependencies (except Linux system libraries)
- Can run on any Linux arm64 system
- Fully portable and self-contained

This method is based on the approach described in [Creating Standalone PHP App Binaries using Static PHP CLI](https://www.bosunegberinde.com/articles/building-php-binary).

## Troubleshooting

### Docker Not Running

If you get errors about Docker not being available:
```bash
# Check if Docker is running
docker info

# Start Docker Desktop (macOS/Windows)
# Or start Docker daemon (Linux)
sudo systemctl start docker
```

### Build Fails in Docker

If the build fails inside Docker:
- Check Docker has enough resources allocated (CPU, RAM, disk space)
- Ensure you have a stable internet connection
- Try running with `--debug` flag: `./build-linux.sh --debug`

### Out of Disk Space

Docker builds can use significant disk space:
```bash
# Clean up unused Docker resources
docker system prune -a

# Check Docker disk usage
docker system df
```

### Port Already in Use

If the web server port is already in use:
```bash
# Use a different port
./run-web-server.sh 8000
```

## PHP Extensions Included

The build includes these PHP extensions required by OpenEMR:

- bcmath
- calendar
- ctype
- curl
- dom
- exif
- fileinfo
- filter
- gd (with JPEG and PNG support)
- iconv
- imagick
- intl
- ldap
- mbstring
- mysqli
- opcache
- openssl
- pcntl
- pdo_mysql
- phar
- redis
- simplexml
- soap
- sockets
- sodium
- tokenizer
- xmlreader
- xmlwriter
- xsl
- zip

**Note**: The build uses PHP (version specified by `PHP_VERSION` environment variable, default: 8.5) with all required extensions statically compiled. OpenEMR 8.4.1 also requires Node.js 24 for the frontend asset build.

## References

- [OpenEMR Official Website](https://www.open-emr.org/)
- [OpenEMR Docker Setup](https://github.com/openemr/openemr/tree/master/docker/release) - Reference for production web server configuration
- [Static PHP CLI](https://github.com/crazywhalecc/static-php-cli)
- [Creating Standalone PHP App Binaries using Static PHP CLI](https://www.bosunegberinde.com/articles/building-php-binary)
- [OpenEMR GitHub](https://github.com/openemr/openemr)

## Support

For issues specific to the Linux arm64 build process, please open an issue in this repository.

For OpenEMR-specific issues, please refer to the [OpenEMR project](https://github.com/openemr/openemr).

