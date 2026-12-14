<?php

declare(strict_types=1);

namespace Bobuild;

use Bobuild\Exception\ApiException;

class Client
{
    public string $domain;
    public string $apiKey;
    public bool $useTls = true;
    public float $timeout = 10.0;

    private readonly HttpClient $http;

    public function __construct(string $domain, string $apiKey, ?HttpClient $http = null)
    {
        $this->domain = $domain;
        $this->apiKey = $apiKey;
        $this->http = $http ?? new CurlHttp();
    }

    public static function create(string $domain, string $apiKey): self
    {
        return new self($domain, $apiKey);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $endpoint): array
    {
        $response = $this->send('GET', $this->makeURL($endpoint));
        if ($response['status'] !== 200) {
            throw new ApiException(
                sprintf('API call failed with status: %d', $response['status']),
                $response['status'],
                $this->retryAfter($response['headers'])
            );
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            throw new ApiException('error parsing JSON response: ' . json_last_error_msg());
        }

        return $data;
    }

    /**
     * One page of a list. An absolute URL is requested as given.
     * A 429 is returned with Retry-After instead of thrown.
     */
    public function getPage(string $endpoint): ListPage
    {
        $url = $this->requestURL($endpoint);
        $response = $this->send('GET', $url);
        $retry = $this->retryAfter($response['headers']);
        if ($response['status'] === 429) {
            return new ListPage(429, [], null, $retry ?? 30, 'Rate limited.', $url);
        }

        $data = json_decode($response['body'], true);
        if ($response['status'] !== 200) {
            $message = is_array($data) && isset($data['error']) && is_string($data['error'])
                ? $data['error']
                : 'HTTP ' . $response['status'];

            return new ListPage($response['status'], [], null, null, $message, $url);
        }

        if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
            return new ListPage($response['status'], [], null, null, 'The endpoint did not return a list.', $url);
        }

        $items = [];
        foreach ($data['items'] as $item) {
            if (!is_array($item)) {
                return new ListPage($response['status'], [], null, null, 'error parsing JSON response: list item is not an object', $url);
            }
            $items[] = $item;
        }

        return new ListPage($response['status'], $items, $this->nextFrom($url, $data, $response['headers']), null, '', $url);
    }

    /**
     * Fetches all pages of a list endpoint.
     *
     * The next page is the JSON `_links.next.href` when the body has one,
     * otherwise the HTTP Link rel="next".
     *
     * @return list<array<string, mixed>>
     */
    public function getList(string $endpoint): array
    {
        $requestURL = $this->makeURL($endpoint);
        $items = [];

        while ($requestURL !== '') {
            $page = $this->getPage($requestURL);
            if ($page->status !== 200 || $page->error !== '') {
                $message = $page->status !== 200
                    ? sprintf('API call failed with status: %d', $page->status)
                    : $page->error;
                throw new ApiException($message, $page->status, $page->retryAfter);
            }
            foreach ($page->items as $item) {
                $items[] = $item;
            }

            $requestURL = $page->next ?? '';
        }

        return $items;
    }

    /**
     * @param array<string, mixed>|object $payload
     */
    public function insert(string $endpoint, array|object $payload): InsertResponse
    {
        return InsertResponse::fromArray($this->requestWrite($endpoint, 'POST', $payload));
    }

    /**
     * @param array<string, mixed>|object $payload
     */
    public function insertMultiple(string $endpoint, array|object $payload): InsertMultipleResponse
    {
        return InsertMultipleResponse::fromArray($this->requestWrite($endpoint, 'POST', $payload));
    }

    /**
     * @param array<string, mixed>|object $payload
     */
    public function modify(string $endpoint, array|object $payload): ModifyResponse
    {
        return ModifyResponse::fromArray($this->requestWrite($endpoint, 'PATCH', $payload));
    }

    public function delete(string $endpoint): DeleteResponse
    {
        return DeleteResponse::fromArray($this->requestWrite($endpoint, 'DELETE', new \stdClass()));
    }

    public function makeURL(string $endpoint): string
    {
        if (str_starts_with($endpoint, 'http://') || str_starts_with($endpoint, 'https://')) {
            $baseURL = $endpoint;
        } elseif ($this->useTls) {
            $baseURL = 'https://' . $this->domain;
        } else {
            $baseURL = 'http://' . $this->domain;
        }

        return $baseURL . '/_api' . $endpoint;
    }

    /**
     * @param array<string, mixed>|object $payload
     * @return array<string, mixed>
     */
    private function requestWrite(string $endpoint, string $method, array|object $payload): array
    {
        $jsonData = json_encode($payload);
        if ($jsonData === false) {
            throw new ApiException('failed to marshal payload: ' . json_last_error_msg());
        }

        $response = $this->send($method, $this->makeURL($endpoint), $jsonData);
        if ($response['status'] !== 200) {
            throw new ApiException(
                sprintf('API call failed with status: %d %s', $response['status'], $response['body']),
                $response['status'],
                $this->retryAfter($response['headers'])
            );
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            throw new ApiException('error parsing JSON response: ' . json_last_error_msg());
        }

        return $data;
    }

    /**
     * @return array{status:int, body:string, headers:array<string, string>}
     */
    private function send(string $method, string $url, ?string $body = null): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
        ];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        return $this->http->send($method, $url, $headers, $body, $this->timeout);
    }

    private function requestURL(string $endpoint): string
    {
        if (preg_match('#^https?://#i', $endpoint)) {
            return $endpoint;
        }

        return $this->makeURL($endpoint);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    private function nextFrom(string $currentURL, array $data, array $headers): ?string
    {
        $href = '';
        if (isset($data['_links']['next']['href']) && is_string($data['_links']['next']['href'])) {
            $href = $data['_links']['next']['href'];
        }
        if ($href === '') {
            $href = $this->parseLinkRel($headers['link'] ?? '', 'next');
        }
        if ($href === '') {
            return null;
        }

        return $this->resolveURL($currentURL, $href);
    }

    /**
     * @param array<string, string> $headers
     */
    private function retryAfter(array $headers): ?int
    {
        $raw = trim($headers['retry-after'] ?? '');
        if ($raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            return max(0, (int) $raw);
        }
        $stamp = strtotime($raw);
        if ($stamp === false) {
            return null;
        }

        return max(0, $stamp - time());
    }

    /**
     * Extracts the rel="next" URL from a Link header and resolves it against the current request URL.
     * Returns an empty string when there is no next page.
     */
    public function nextLinkURL(string $currentURL, string $linkHeader): string
    {
        $next = $this->parseLinkRel($linkHeader, 'next');
        if ($next === '') {
            return '';
        }

        return $this->resolveURL($currentURL, $next);
    }

    /**
     * Finds the URI for the given relation in an RFC 8288 Link header.
     */
    public function parseLinkRel(string $linkHeader, string $rel): string
    {
        foreach (explode(',', $linkHeader) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $href = '';
            $matched = false;

            foreach (explode(';', $part) as $param) {
                $param = trim($param);
                if (str_starts_with($param, '<') && str_ends_with($param, '>')) {
                    $href = substr($param, 1, -1);
                    continue;
                }

                $eqPos = strpos($param, '=');
                if ($eqPos === false) {
                    continue;
                }

                $key = strtolower(trim(substr($param, 0, $eqPos)));
                $value = trim(trim(substr($param, $eqPos + 1)), '"');
                if ($key === 'rel') {
                    foreach (preg_split('/\s+/', $value) ?: [] as $r) {
                        if ($r === $rel) {
                            $matched = true;
                            break;
                        }
                    }
                }
            }

            if ($matched && $href !== '') {
                return $href;
            }
        }

        return '';
    }

    private function resolveURL(string $base, string $ref): string
    {
        $refParts = parse_url($ref);
        if ($refParts === false) {
            throw new ApiException('error parsing Link next URL');
        }

        // Absolute URL
        if (isset($refParts['scheme'])) {
            return $ref;
        }

        $baseParts = parse_url($base);
        if ($baseParts === false || !isset($baseParts['scheme'], $baseParts['host'])) {
            throw new ApiException('error parsing current URL');
        }

        $scheme = $baseParts['scheme'];
        $host = $baseParts['host'];
        $port = isset($baseParts['port']) ? ':' . $baseParts['port'] : '';
        $authority = $scheme . '://' . $host . $port;

        if (str_starts_with($ref, '/')) {
            return $authority . $ref;
        }

        $basePath = $baseParts['path'] ?? '/';
        $dir = preg_replace('#/[^/]*$#', '/', $basePath) ?? '/';

        return $authority . $dir . $ref;
    }
}
