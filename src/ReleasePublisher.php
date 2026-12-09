<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use RuntimeException;

final readonly class ReleasePublisher
{
    public function __construct(
        private ProcessRunnerInterface $processRunner,
        private ReleaseNotesRenderer $notesRenderer = new ReleaseNotesRenderer(),
    ) {
    }

    /**
     * @return array{tags: list<string>, summaryMarkdown: string}
     */
    public function publishAll(
        string $artifactsRootDir,
        string $openEmrTag,
        string $phpLine,
        string $phpPatchVersion,
        string $freebsdVersion,
        string $releaseDate,
        string $repo = ReleaseNotesRenderer::DEFAULT_REPO,
        bool $dryRun = false,
    ): array {
        $normalizedTag = ReleaseNaming::normalizeOpenEmrTag($openEmrTag);
        $validDate = ReleaseNaming::validateReleaseDate($releaseDate);
        $targets = ReleaseNaming::targets($freebsdVersion);

        $validatedBundles = [];
        foreach ($targets as $target) {
            $bundleDir = rtrim($artifactsRootDir, '/') . '/' . $target->id;
            $assetPaths = [];
            foreach (ReleaseNaming::expectedAssets($target, $normalizedTag) as $assetName) {
                $fullPath = $bundleDir . '/' . $assetName;
                if (!is_file($fullPath) || filesize($fullPath) === 0) {
                    throw new RuntimeException(
                        "Missing or empty release asset for {$target->id}: {$fullPath}",
                    );
                }
                $assetPaths[] = $fullPath;
            }
            $validatedBundles[$target->id] = [
                'target' => $target,
                'tag' => ReleaseNaming::releaseTag($target, $phpLine, $normalizedTag, $validDate),
                'notes' => $this->notesRenderer->render(
                    $target,
                    $normalizedTag,
                    $phpLine,
                    $phpPatchVersion,
                    $validDate,
                    $repo,
                ),
                'assets' => $assetPaths,
            ];
        }

        $publishedTags = [];
        $summaryLines = [
            '## Published OpenEMR Static Binary Forge Releases',
            '',
            "- **OpenEMR Tag**: `{$normalizedTag}`",
            "- **PHP Version**: `{$phpPatchVersion}` (`{$phpLine}` series)",
            "- **Release Date**: `{$validDate}`",
            '- **Mode**: ' . ($dryRun ? 'Dry Run (no GitHub Releases modified)' : 'Live Publication'),
            '',
            '| Platform | Arch | Release Tag | Assets |',
            '|----------|------|-------------|--------|',
        ];

        foreach ($validatedBundles as $bundle) {
            /** @var PlatformTarget $target */
            $target = $bundle['target'];
            $tag = $bundle['tag'];
            $assets = $bundle['assets'];

            if (!$dryRun) {
                $this->publishSingleRelease($repo, $tag, $bundle['notes'], $assets);
            }

            $publishedTags[] = $tag;
            $assetCount = count($assets);
            $releaseLink = "https://github.com/{$repo}/releases/tag/{$tag}";
            $summaryLines[] = "| `{$target->osType}` | `{$target->arch}` | [`{$tag}`]({$releaseLink}) | {$assetCount} files |";
        }

        return [
            'tags' => $publishedTags,
            'summaryMarkdown' => implode("\n", $summaryLines) . "\n",
        ];
    }

    /**
     * @param list<string> $assetPaths
     */
    private function publishSingleRelease(string $repo, string $tag, string $notes, array $assetPaths): void
    {
        $notesFile = sys_get_temp_dir() . '/forge-notes-' . bin2hex(random_bytes(8)) . '.md';
        file_put_contents($notesFile, $notes);

        try {
            $viewResult = $this->processRunner->run([
                'gh',
                'release',
                'view',
                $tag,
                '--repo',
                $repo,
            ]);

            if ($viewResult->isSuccess()) {
                $uploadCmd = array_merge(
                    ['gh', 'release', 'upload', $tag],
                    $assetPaths,
                    ['--clobber', '--repo', $repo],
                );
                $uploadResult = $this->processRunner->run($uploadCmd);
                if (!$uploadResult->isSuccess()) {
                    throw new RuntimeException(
                        "Failed uploading assets to existing release {$tag}: {$uploadResult->stderr}",
                    );
                }

                $editResult = $this->processRunner->run([
                    'gh',
                    'release',
                    'edit',
                    $tag,
                    '--title',
                    $tag,
                    '--notes-file',
                    $notesFile,
                    '--draft=false',
                    '--repo',
                    $repo,
                ]);
                if (!$editResult->isSuccess()) {
                    throw new RuntimeException(
                        "Failed updating metadata on existing release {$tag}: {$editResult->stderr}",
                    );
                }

                return;
            }

            $createCmd = array_merge(
                ['gh', 'release', 'create', $tag],
                $assetPaths,
                [
                    '--title',
                    $tag,
                    '--notes-file',
                    $notesFile,
                    '--repo',
                    $repo,
                ],
            );
            $createResult = $this->processRunner->run($createCmd);
            if (!$createResult->isSuccess()) {
                throw new RuntimeException("Failed creating release {$tag}: {$createResult->stderr}");
            }
        } finally {
            @unlink($notesFile);
        }
    }
}
