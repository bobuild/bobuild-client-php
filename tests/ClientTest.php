<?php

declare(strict_types=1);

namespace Bobuild\Tests;

use Bobuild\Client;
use Bobuild\InsertResponse;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private ?TestHttpServer $server = null;

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop();
            $this->server = null;
        }
        parent::tearDown();
    }

    public function testGetUser(): void
    {
        $this->server = new TestHttpServer(<<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/_api/users/123') {
    http_response_code(404);
    echo 'not found';
    return true;
}
header('Content-Type: application/json');
echo json_encode([
    'id' => '123',
    'name' => 'Alice',
    'email' => 'alice@example.com',
]);
return true;
PHP);

        $client = $this->testClient('test-api-key');
        $user = $client->get('/users/123');

        self::assertSame('Alice', $user['name']);
        self::assertSame('alice@example.com', $user['email']);
    }

    public function testCreateUser(): void
    {
        $this->server = new TestHttpServer(<<<'PHP'
<?php
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($method !== 'POST' || $path !== '/_api/insert') {
    http_response_code(404);
    echo 'not found';
    return true;
}
header('Content-Type: application/json');
echo json_encode([
    'success' => true,
    'object' => 'user',
    'id' => 1,
]);
return true;
PHP);

        $client = $this->testClient('test-api-key');
        $response = $client->insert('/insert', [
            'name' => 'Bob',
            'email' => 'bob@example.com',
        ]);

        self::assertInstanceOf(InsertResponse::class, $response);
        self::assertTrue($response->success);
        self::assertSame('user', $response->object);
        self::assertSame(1, $response->id);
    }

    public function testGetListFollowsNextLink(): void
    {
        $this->server = new TestHttpServer(<<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/_api/customers') {
    http_response_code(404);
    echo 'not found';
    return true;
}

$page = $_GET['page'] ?? '1';
$host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
$serverURL = 'http://' . $host;

header('Content-Type: application/json');
if ($page === '' || $page === '1') {
    header('Link: <' . $serverURL . '/_api/customers?page=2>; rel="next"');
    echo json_encode([
        'page' => 1,
        'total' => 3,
        'items' => [
            ['id' => '1', 'name' => 'Alice', 'email' => 'alice@example.com'],
            ['id' => '2', 'name' => 'Bob', 'email' => 'bob@example.com'],
        ],
    ]);
    return true;
}

if ($page === '2') {
    echo json_encode([
        'page' => 2,
        'total' => 3,
        'items' => [
            ['id' => '3', 'name' => 'Carol', 'email' => 'carol@example.com'],
        ],
    ]);
    return true;
}

http_response_code(404);
echo 'not found';
return true;
PHP);

        $client = $this->testClient('test-api-key');
        $customers = $client->getList('/customers');

        self::assertCount(3, $customers);
        self::assertSame('Alice', $customers[0]['name']);
        self::assertSame('Carol', $customers[2]['name']);
    }

    public function testNextLinkURL(): void
    {
        $client = Client::create('example.com', 'key');

        $got = $client->nextLinkURL(
            'https://example.com/_api/customers',
            '</_api/customers?page=2>; rel="next"'
        );
        self::assertSame('https://example.com/_api/customers?page=2', $got);

        $got = $client->nextLinkURL(
            'https://example.com/_api/customers',
            '<https://example.com/_api/customers?page=2>; rel="next"'
        );
        self::assertSame('https://example.com/_api/customers?page=2', $got);
    }

    public function testParseLinkRel(): void
    {
        $client = Client::create('example.com', 'key');
        $header = '<https://example.com/a?page=1>; rel="prev", </_api/a?page=3>; rel="next"';

        self::assertSame('/_api/a?page=3', $client->parseLinkRel($header, 'next'));
        self::assertSame('', $client->parseLinkRel($header, 'last'));
    }

    public function testGetSendsBearerToken(): void
    {
        $authFile = tempnam(sys_get_temp_dir(), 'bobuild_auth_');
        self::assertNotFalse($authFile);

        $authFileExport = var_export($authFile, true);
        $this->server = new TestHttpServer(<<<PHP
<?php
\$auth = \$_SERVER['HTTP_AUTHORIZATION']
    ?? \$_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? '';
file_put_contents($authFileExport, \$auth);
header('Content-Type: application/json');
echo json_encode(['ok' => true]);
return true;
PHP);

        try {
            $client = $this->testClient('secret-token');
            $client->get('/ping');
            self::assertSame('Bearer secret-token', trim((string) file_get_contents($authFile)));
        } finally {
            @unlink($authFile);
        }
    }

    private function testClient(string $apiKey): Client
    {
        self::assertNotNull($this->server);
        $client = Client::create($this->server->host(), $apiKey);
        $client->useTls = false;

        return $client;
    }
}
