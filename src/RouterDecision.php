<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

final readonly class RouterDecision
{
    public const ACTION_SERVE_STATIC = 'serve_static';
    public const ACTION_INCLUDE_PHP = 'include_php';
    public const ACTION_NOT_FOUND = 'not_found';

    /**
     * @param array<string, string> $serverOverrides
     */
    public function __construct(
        public string $action,
        public ?string $scriptPath = null,
        public array $serverOverrides = [],
    ) {
    }
}
