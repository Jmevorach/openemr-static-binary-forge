<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use InvalidArgumentException;

final class ReleaseNaming
{
    public static function normalizeOpenEmrTag(string $version): string
    {
        $trimmed = trim($version);
        $withoutV = ltrim($trimmed, 'vV');
        if (preg_match('/^\d+(?:_\d+)+$/', $withoutV) !== 1) {
            throw new InvalidArgumentException("Invalid OpenEMR tag format: {$version}");
        }

        return 'v' . $withoutV;
    }

    public static function openEmrVersionWithoutV(string $tag): string
    {
        return substr(self::normalizeOpenEmrTag($tag), 1);
    }

    public static function dottedOpenEmrVersion(string $tag): string
    {
        return str_replace('_', '.', self::openEmrVersionWithoutV($tag));
    }

    public static function phpMajorMinor(string $phpVersion): string
    {
        $trimmed = trim($phpVersion);
        if (preg_match('/^(\d+\.\d+)(?:\.\d+)?$/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid PHP version format: {$phpVersion}");
        }

        return $matches[1];
    }

    public static function phpSelector(string $phpVersion): string
    {
        return 'php' . str_replace('.', '', self::phpMajorMinor($phpVersion));
    }

    public static function validateReleaseDate(string $releaseDate): string
    {
        $trimmed = trim($releaseDate);
        if (preg_match('/^(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])(\d{4})$/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Release date must be valid MMDDYYYY: {$releaseDate}");
        }

        $month = (int) $matches[1];
        $day = (int) $matches[2];
        $year = (int) $matches[3];
        if (!checkdate($month, $day, $year)) {
            throw new InvalidArgumentException("Release date is not a real calendar date: {$releaseDate}");
        }

        return $trimmed;
    }

    public static function chronologicalDate(string $releaseDate): string
    {
        $valid = self::validateReleaseDate($releaseDate);
        return substr($valid, 4, 4) . substr($valid, 0, 4);
    }

    /**
     * @return array<string, PlatformTarget>
     */
    public static function targets(string $freebsdVersion = '15.1'): array
    {
        $trimmedFreebsd = trim($freebsdVersion);
        if (preg_match('/^\d+\.\d+$/', $trimmedFreebsd) !== 1) {
            throw new InvalidArgumentException("Invalid FreeBSD version: {$freebsdVersion}");
        }

        return [
            'linux_amd64' => new PlatformTarget(
                id: 'linux_amd64',
                osType: 'linux_amd64',
                binaryOs: 'linux',
                arch: 'amd64',
                directory: 'linux_amd64',
                runnerDescription: 'GitHub Actions ubuntu-latest native x86_64 runner',
                includeUnversionedPhar: true,
                usesTarballPackage: false,
            ),
            'linux_arm64' => new PlatformTarget(
                id: 'linux_arm64',
                osType: 'linux_arm64',
                binaryOs: 'linux',
                arch: 'arm64',
                directory: 'linux_arm64',
                runnerDescription: 'GitHub Actions ubuntu-26.04-arm native ARM64 runner',
                includeUnversionedPhar: true,
                usesTarballPackage: false,
            ),
            'mac_os' => new PlatformTarget(
                id: 'mac_os',
                osType: 'mac_os',
                binaryOs: 'macos',
                arch: 'arm64',
                directory: 'mac_os',
                runnerDescription: 'GitHub Actions macos-latest native Apple Silicon (arm64) runner',
                includeUnversionedPhar: false,
                usesTarballPackage: false,
            ),
            'freebsd' => new PlatformTarget(
                id: 'freebsd',
                osType: 'freebsd' . $trimmedFreebsd,
                binaryOs: 'freebsd',
                arch: 'amd64',
                directory: 'freebsd',
                runnerDescription: "GitHub Actions ubuntu-latest + FreeBSD {$trimmedFreebsd} KVM VM (amd64)",
                includeUnversionedPhar: false,
                usesTarballPackage: true,
            ),
        ];
    }

    public static function target(string $targetId, string $freebsdVersion = '15.1'): PlatformTarget
    {
        $all = self::targets($freebsdVersion);
        if (!isset($all[$targetId])) {
            throw new InvalidArgumentException("Unknown target ID: {$targetId}");
        }

        return $all[$targetId];
    }

    public static function releaseTag(
        PlatformTarget $target,
        string $phpVersion,
        string $openEmrTag,
        string $releaseDate,
    ): string {
        $normalizedTag = self::normalizeOpenEmrTag($openEmrTag);
        $selector = self::phpSelector($phpVersion);
        $validDate = self::validateReleaseDate($releaseDate);

        return sprintf(
            '%s-%s-openemr-%s-%s-%s',
            $target->osType,
            $selector,
            $normalizedTag,
            $target->arch,
            $validDate,
        );
    }

    /**
     * @return list<string>
     */
    public static function expectedAssets(PlatformTarget $target, string $openEmrTag): array
    {
        $tag = self::normalizeOpenEmrTag($openEmrTag);
        $primaryPackage = $target->usesTarballPackage
            ? "openemr-{$tag}-{$target->binaryOs}-{$target->arch}.tar.gz"
            : "openemr-{$tag}-{$target->binaryOs}-{$target->arch}";

        $assets = [
            $primaryPackage,
            "openemr-{$tag}.phar",
        ];

        if ($target->includeUnversionedPhar) {
            $assets[] = 'openemr.phar';
        }

        $assets[] = "php-cgi-{$tag}-{$target->binaryOs}-{$target->arch}";
        $assets[] = "php-cli-{$tag}-{$target->binaryOs}-{$target->arch}";
        $assets[] = "php-fpm-{$tag}-{$target->binaryOs}-{$target->arch}";

        return $assets;
    }
}
