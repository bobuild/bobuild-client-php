<?php

declare(strict_types=1);

namespace Bobuild\Tests;

/**
 * Starts a PHP built-in server with a given router script and tears it down.
 */
final class TestHttpServer
{
    private string $host;
    /** @var resource|false */
    private $process = false;
    private string $routerPath;

    public function __construct(string $routerSource)
    {
        $this->routerPath = tempnam(sys_get_temp_dir(), 'bobuild_router_') . '.php';
        file_put_contents($this->routerPath, $routerSource);

        $port = self::findFreePort();
        $this->host = '127.0.0.1:' . $port;

        $cmd = sprintf(
            'php -S %s %s',
            escapeshellarg($this->host),
            escapeshellarg($this->routerPath)
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', sys_get_temp_dir() . '/bobuild-php-server.log', 'a'],
            2 => ['file', sys_get_temp_dir() . '/bobuild-php-server.log', 'a'],
        ];

        $this->process = proc_open($cmd, $descriptors, $pipes, sys_get_temp_dir());
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Failed to start PHP built-in server');
        }

        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if (is_resource($fp)) {
                fclose($fp);
                return;
            }
            usleep(20000);
        }

        $this->stop();
        throw new \RuntimeException('PHP built-in server did not become ready');
    }

    public function host(): string
    {
        return $this->host;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if (!empty($status['running']) && !empty($status['pid'])) {
                if (function_exists('posix_kill')) {
                    posix_kill((int) $status['pid'], 15);
                } else {
                    proc_terminate($this->process);
                }
            }
            proc_close($this->process);
            $this->process = false;
        }

        if ($this->routerPath !== '' && file_exists($this->routerPath)) {
            @unlink($this->routerPath);
            $this->routerPath = '';
        }
    }

    private static function findFreePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new \RuntimeException("Could not allocate free port: $errstr");
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        if ($name === false || !str_contains($name, ':')) {
            throw new \RuntimeException('Could not determine free port');
        }

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
