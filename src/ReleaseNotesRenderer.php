<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

final class ReleaseNotesRenderer
{
    public const DEFAULT_REPO = 'Jmevorach/openemr-static-binary-forge';

    public function render(
        PlatformTarget $target,
        string $openEmrTag,
        string $phpLine,
        string $phpPatchVersion,
        string $releaseDate,
        string $repo = self::DEFAULT_REPO,
    ): string {
        $normalizedTag = ReleaseNaming::normalizeOpenEmrTag($openEmrTag);
        $versionNoV = ReleaseNaming::openEmrVersionWithoutV($normalizedTag);
        $releaseTag = ReleaseNaming::releaseTag($target, $phpLine, $normalizedTag, $releaseDate);
        $guideUrl = "https://github.com/{$repo}/blob/main/{$target->directory}/README.md";

        $header = implode("\n", [
            'Build Name Syntax: ${os_type}-${php_version}-openemr-v${openemr_version}-${cpu_architecture}-${date_in_MMDDYYYY}',
            "Build Name: {$releaseTag}",
            "PHP Patch Version: {$phpPatchVersion}",
            "OpenEMR Tag: {$normalizedTag}",
            '',
            "Built automatically in {$target->runnerDescription}.",
            '',
        ]);

        $instructions = match ($target->id) {
            'mac_os' => implode("\n", [
                'To test; download contents to "mac_os" directory and then in that directory run "./run-web-server.sh" or follow the instructions in the "mac_os/apache_cgi" or "mac_os/apache_fpm" directory.',
                '',
                "For detailed instructions on building your own, fully customizable binaries for macOS please see the full guide here: {$guideUrl}",
            ]),
            'freebsd' => implode("\n", [
                'To test:',
                '',
                'On macOS (via QEMU VM):',
                'Create a dist directory inside the freebsd/ folder of this project.',
                'Download the release tarball into that dist/ folder.',
                'For a realistic Apache setup (Recommended): Run ./run-freebsd-apache.sh --arch amd64 from the freebsd/ directory.',
                'For a quick test (Built-in PHP server): Run ./run-freebsd-vm.sh --arch amd64 from the freebsd/ directory.',
                '',
                'On Native FreeBSD (amd64):',
                'Extract the tarball.',
                'Option A (Simple): Add the run-web-server.sh script to the extracted directory and run ./run-web-server.sh.',
                'Option B (Apache Integration): Use the configuration and scripts in the freebsd/apache_cgi or freebsd/apache_fpm directories to host OpenEMR with Apache HTTP Server.',
                "For detailed instructions on building your own, fully customizable binaries for FreeBSD, please see the full guide here: {$guideUrl}",
            ]),
            default => implode("\n", [
                "To test; download contents to the \"{$target->directory}\" directory and then in that directory run \"./run-web-server.sh\" or follow the directions in the \"apache*\" folders.",
                '',
                "For detailed instructions on building your own, fully customizable binaries for Linux ({$target->arch}) please see the full guide here: {$guideUrl}",
            ]),
        };

        $contentsLines = ['File contents', ''];
        if ($target->usesTarballPackage) {
            $contentsLines[] = "openemr-{$normalizedTag}-{$target->binaryOs}-{$target->arch}.tar.gz - Packaged binary, bundled shared libraries, and PHAR";
        } else {
            $contentsLines[] = "openemr-{$normalizedTag}-{$target->binaryOs}-{$target->arch} - Packaged binary and PHAR (MicroSFX)";
        }

        $contentsLines[] = "openemr-{$normalizedTag}.phar - OpenEMR source code for tag {$versionNoV} as a PHP PHAR.";
        if ($target->includeUnversionedPhar) {
            $contentsLines[] = "openemr.phar - OpenEMR source code for tag {$versionNoV} as a PHP PHAR.";
        }
        $contentsLines[] = "php-cgi-{$normalizedTag}-{$target->binaryOs}-{$target->arch} - PHP CGI binary";
        $contentsLines[] = "php-cli-{$normalizedTag}-{$target->binaryOs}-{$target->arch} - PHP CLI binary";
        $contentsLines[] = "php-fpm-{$normalizedTag}-{$target->binaryOs}-{$target->arch} - PHP FPM binary";

        return $header . $instructions . "\n\n" . implode("\n", $contentsLines) . "\n";
    }
}
