#!/usr/bin/env php
<?php

declare(strict_types=1);

ini_set('memory_limit', '2048M');
ini_set('phar.readonly', '0');

require_once dirname(__DIR__) . '/src/autoload.php';

use OpenEMR\StaticBinaryForge\CliApplication;
use OpenEMR\StaticBinaryForge\StreamHttpClient;

$forgeEntrypoint = static function (array $argv): int {
    $token = getenv('GH_TOKEN');
    if (!is_string($token) || $token === '') {
        $token = getenv('GITHUB_TOKEN');
    }
    $resolvedToken = is_string($token) && $token !== '' ? $token : null;

    $app = new CliApplication(new StreamHttpClient($resolvedToken));
    return $app->run($argv);
};

if (!defined('FORGE_DISABLE_AUTORUN')) {
    // @codeCoverageIgnoreStart
    exit($forgeEntrypoint($argv));
    // @codeCoverageIgnoreEnd
}

return $forgeEntrypoint;
