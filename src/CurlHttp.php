<?php

declare(strict_types=1);

namespace Bobuild;

use Bobuild\Exception\ApiException;

/**
 * HTTP through ext-curl.
 */
final class CurlHttp implements HttpClient
{
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            $prefix = $method === 'GET' ? 'error creating HTTP request' : 'failed to create HTTP request';
            throw new ApiException($prefix);
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => (int) ceil($timeout),
            CURLOPT_HEADER => true,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            $prefix = $method === 'GET' ? 'error making GET request: ' : 'failed to send HTTP request: ';
            throw new ApiException($prefix . $error);
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $headerBlock = substr($raw, 0, $headerSize);
        $payload = substr($raw, $headerSize);

        return [
            'status' => $status,
            'body' => $payload,
            'headers' => self::headers($headerBlock),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function headers(string $headerBlock): array
    {
        $headers = [];
        foreach (preg_split("/\r\n|\n|\r/", $headerBlock) ?: [] as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            if ($name === '') {
                continue;
            }
            $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
        }

        return $headers;
    }
}
