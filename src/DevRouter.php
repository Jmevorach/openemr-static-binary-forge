<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

final class DevRouter
{
    /** @var list<string> */
    private const ENTRY_POINTS = [
        '/interface/main/main.php',
        '/interface/main.php',
        '/main.php',
        '/index.php',
    ];

    public static function resolveWebRoot(?string $envWebRoot = null, string $defaultRoot = '/build/openemr'): string
    {
        $candidate = $envWebRoot ?? getenv('OPENEMR_WEB_ROOT');
        if (is_string($candidate) && $candidate !== '') {
            return rtrim($candidate, '/');
        }

        return rtrim($defaultRoot, '/');
    }

    public static function resolve(string $webRoot, string $requestUri): RouterDecision
    {
        $realRoot = realpath($webRoot);
        if ($realRoot === false || !is_dir($realRoot)) {
            return new RouterDecision(RouterDecision::ACTION_NOT_FOUND);
        }

        $rawPath = (string) parse_url($requestUri, PHP_URL_PATH);
        $decodedPath = rawurldecode($rawPath === '' ? '/' : $rawPath);
        if (str_contains($decodedPath, "\0") || preg_match('#(?:^|/)\.\.(?:/|$)#', $decodedPath) === 1) {
            return new RouterDecision(RouterDecision::ACTION_NOT_FOUND);
        }

        $relativePath = '/' . ltrim($decodedPath, '/');
        $candidate = $realRoot . ($relativePath === '/' ? '' : $relativePath);

        if ($relativePath !== '/' && is_file($candidate)) {
            $realCandidate = realpath($candidate);
            if ($realCandidate === false || !str_starts_with($realCandidate, $realRoot . '/')) {
                return new RouterDecision(RouterDecision::ACTION_NOT_FOUND);
            }

            if (strtolower(pathinfo($realCandidate, PATHINFO_EXTENSION)) !== 'php') {
                return new RouterDecision(RouterDecision::ACTION_SERVE_STATIC);
            }

            return self::includeDecision($realRoot, $relativePath, $realCandidate);
        }

        if (is_dir($candidate)) {
            $dirIndexRel = rtrim($relativePath, '/') . '/index.php';
            $dirIndexAbs = $realRoot . $dirIndexRel;
            if (is_file($dirIndexAbs)) {
                return self::includeDecision($realRoot, $dirIndexRel, $dirIndexAbs);
            }
        }

        if ($relativePath === '/') {
            foreach (self::ENTRY_POINTS as $entryRel) {
                $entryAbs = $realRoot . $entryRel;
                if (is_file($entryAbs)) {
                    return self::includeDecision($realRoot, $entryRel, $entryAbs);
                }
            }
        }

        return new RouterDecision(RouterDecision::ACTION_NOT_FOUND);
    }

    /**
     * @param array<string, mixed> $server
     * @param (callable(int): void)|null $statusEmitter
     */
    public static function dispatch(
        string $webRoot,
        array &$server,
        ?callable $statusEmitter = null,
    ): bool {
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $decision = self::resolve($webRoot, $uri);

        if ($decision->action === RouterDecision::ACTION_SERVE_STATIC) {
            return false;
        }

        if ($decision->action === RouterDecision::ACTION_NOT_FOUND || $decision->scriptPath === null) {
            if ($statusEmitter !== null) {
                $statusEmitter(404);
            } else {
                http_response_code(404);
            }
            echo '404 Not Found';
            return true;
        }

        foreach ($decision->serverOverrides as $key => $value) {
            $server[$key] = $value;
        }

        chdir(dirname($decision->scriptPath));
        require $decision->scriptPath;
        return true;
    }

    private static function includeDecision(string $realRoot, string $relativePath, string $scriptPath): RouterDecision
    {
        return new RouterDecision(
            RouterDecision::ACTION_INCLUDE_PHP,
            $scriptPath,
            [
                'DOCUMENT_ROOT' => $realRoot,
                'SCRIPT_FILENAME' => $scriptPath,
                'SCRIPT_NAME' => $relativePath,
                'PHP_SELF' => $relativePath,
            ],
        );
    }
}
