<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

interface HttpClientInterface
{
    /**
     * @param array<string, string> $headers
     */
    public function request(string $method, string $url, array $headers = [], ?string $jsonBody = null): HttpResponse;
}
