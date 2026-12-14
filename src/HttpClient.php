<?php

declare(strict_types=1);

namespace Bobuild;

/**
 * One HTTP request. CurlHttp is the default; WordPress passes its own.
 */
interface HttpClient
{
    /**
     * @param array<string, string> $headers Header name => value.
     * @return array{status:int, body:string, headers:array<string, string>} Status, raw body, and lowercase headers.
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array;
}
