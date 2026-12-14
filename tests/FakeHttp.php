<?php

declare(strict_types=1);

namespace Bobuild\Tests;

use Bobuild\HttpClient;

final class FakeHttp implements HttpClient
{
    /** @var list<array{method:string, url:string, headers:array<string, string>, body:?string}> */
    public array $requests = [];

    /** @var list<array{status:int, body:string, headers:array<string, string>}> */
    public array $script = [];

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
        ];
        $next = array_shift($this->script);

        return $next ?? [
            'status' => 500,
            'body' => '',
            'headers' => [],
        ];
    }
}
