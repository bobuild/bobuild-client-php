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

    public function __construct(string $domain, string $apiKey)
    {
        $this->domain = $domain;
        $this->apiKey = $apiKey;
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
        [$data] = $this->requestGet($this->makeURL($endpoint));

        return $data;
    }

    /**
     * Fetches all pages of a list endpoint, following Link rel="next".
     *
     * @return list<array<string, mixed>>
     */
    public function getList(string $endpoint): array
    {
        $requestURL = $this->makeURL($endpoint);
        $items = [];

        while ($requestURL !== '') {
            [$data, $linkHeader] = $this->requestGet($requestURL);
            foreach ($data['items'] ?? [] as $item) {
                if (!is_array($item)) {
                    throw new ApiException('error parsing JSON response: list item is not an object');
                }
                $items[] = $item;
            }

            $requestURL = $this->nextLinkURL($requestURL, $linkHeader);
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
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function requestGet(string $requestURL): array
    {
        $ch = curl_init($requestURL);
        if ($ch === false) {
            throw new ApiException('error creating HTTP request');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiKey,
            ],
            CURLOPT_TIMEOUT => (int) ceil($this->timeout),
            CURLOPT_HEADER => true,
        ]);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new ApiException('error making GET request: ' . $error);
        }

        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $headerBlock = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);

        if ($statusCode !== 200) {
            throw new ApiException(sprintf('API call failed with status: %d', $statusCode));
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new ApiException('error parsing JSON response: ' . json_last_error_msg());
        }

        return [$data, $this->extractLinkHeader($headerBlock)];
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

        $ch = curl_init($this->makeURL($endpoint));
        if ($ch === false) {
            throw new ApiException('failed to create HTTP request');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $jsonData,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiKey,
            ],
            CURLOPT_TIMEOUT => (int) ceil($this->timeout),
        ]);

        $body = curl_exec($ch);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new ApiException('failed to send HTTP request: ' . $error);
        }

        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($statusCode !== 200) {
            throw new ApiException(sprintf('API call failed with status: %d %s', $statusCode, $body));
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new ApiException('error parsing JSON response: ' . json_last_error_msg());
        }

        return $data;
    }

    private function extractLinkHeader(string $headerBlock): string
    {
        $links = [];
        foreach (preg_split("/\r\n|\n|\r/", $headerBlock) ?: [] as $line) {
            if (stripos($line, 'Link:') === 0) {
                $links[] = trim(substr($line, 5));
            }
        }

        return implode(', ', $links);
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
