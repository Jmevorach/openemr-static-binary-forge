<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use RuntimeException;

final readonly class StreamHttpClient implements HttpClientInterface
{
    public function __construct(
        private ?string $githubToken = null,
        private int $timeoutSeconds = 30,
    ) {
    }

    public function request(string $method, string $url, array $headers = [], ?string $jsonBody = null): HttpResponse
    {
        $headerLines = [
            'User-Agent: openemr-static-binary-forge/2.0',
            'Accept: application/json',
        ];

        $host = (string) parse_url($url, PHP_URL_HOST);
        if (
            $this->githubToken !== null
            && $this->githubToken !== ''
            && ($host === 'api.github.com' || str_starts_with($host, '127.0.0.1'))
            && !isset($headers['Authorization'])
        ) {
            $headerLines[] = 'Authorization: Bearer ' . $this->githubToken;
        }

        if ($jsonBody !== null && !isset($headers['Content-Type'])) {
            $headerLines[] = 'Content-Type: application/json';
        }

        foreach ($headers as $name => $value) {
            $headerLines[] = "{$name}: {$value}";
        }

        $options = [
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'ignore_errors' => true,
                'timeout' => $this->timeoutSeconds,
                'content' => $jsonBody ?? '',
            ],
        ];

        $context = stream_context_create($options);
        $responseHeaders = [];
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            throw new RuntimeException("HTTP {$method} request failed for URL: {$url}");
        }

        $meta = stream_get_meta_data($stream);
        $wrapperData = $meta['wrapper_data'] ?? [];
        if (is_array($wrapperData)) {
            $responseHeaders = $wrapperData;
        }
        $body = (string) stream_get_contents($stream);
        fclose($stream);

        $statusCode = self::parseStatusCode($responseHeaders);
        return new HttpResponse($statusCode, $body);
    }

    /**
     * @param array<int|string, mixed> $responseHeaders
     */
    public static function parseStatusCode(array $responseHeaders): int
    {
        $statusCode = 200;
        foreach ($responseHeaders as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $statusCode = (int) $matches[1];
            }
        }
        return $statusCode;
    }
}
