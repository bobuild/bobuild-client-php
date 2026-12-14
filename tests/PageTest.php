<?php

declare(strict_types=1);

namespace Bobuild\Tests;

use Bobuild\Client;
use Bobuild\Exception\ApiException;
use PHPUnit\Framework\TestCase;

final class PageTest extends TestCase
{
    public function testGetPageFollowsTheJsonNextUrlAsReturned(): void
    {
        $http = new FakeHttp();
        $http->script[] = [
            'status' => 200,
            'headers' => [],
            'body' => (string) json_encode([
                'items' => [['id' => 1]],
                '_links' => ['next' => ['href' => 'https://makers.example/_api/projects?ID:gt=293']],
            ]),
        ];
        $http->script[] = [
            'status' => 200,
            'headers' => [],
            'body' => (string) json_encode(['items' => [['id' => 2]]]),
        ];

        $client = new Client('app.bobuild.com', 'secret', $http);
        $page = $client->getPage('/projects');

        self::assertSame('https://app.bobuild.com/_api/projects', $http->requests[0]['url']);
        self::assertSame('https://makers.example/_api/projects?ID:gt=293', $page->next);
        self::assertSame('Bearer secret', $http->requests[0]['headers']['Authorization']);

        $next = $client->getPage((string) $page->next);
        self::assertSame('https://makers.example/_api/projects?ID:gt=293', $http->requests[1]['url']);
        self::assertSame(2, $next->items[0]['id']);
        self::assertNull($next->next);
    }

    public function testGetPagePrefersTheJsonLinkOverTheHeader(): void
    {
        $http = new FakeHttp();
        $http->script[] = [
            'status' => 200,
            'headers' => ['link' => '</_api/projects?page=9>; rel="next"'],
            'body' => (string) json_encode([
                'items' => [],
                '_links' => ['next' => ['href' => 'https://makers.example/_api/projects?ID:gt=1']],
            ]),
        ];

        $page = (new Client('app.bobuild.com', 'secret', $http))->getPage('/projects');

        self::assertSame('https://makers.example/_api/projects?ID:gt=1', $page->next);
    }

    public function testGetPageResolvesARelativeJsonLink(): void
    {
        $http = new FakeHttp();
        $http->script[] = [
            'status' => 200,
            'headers' => [],
            'body' => (string) json_encode([
                'items' => [],
                '_links' => ['next' => ['href' => '/_api/projects?ID:gt=293']],
            ]),
        ];

        $page = (new Client('app.bobuild.com', 'secret', $http))->getPage('/projects');

        self::assertSame('https://app.bobuild.com/_api/projects?ID:gt=293', $page->next);
    }

    public function testGetPageReturnsRetryAfterOn429(): void
    {
        $http = new FakeHttp();
        $http->script[] = [
            'status' => 429,
            'headers' => ['retry-after' => '12'],
            'body' => '',
        ];

        $page = (new Client('app.bobuild.com', 'secret', $http))->getPage('/projects');

        self::assertSame(429, $page->status);
        self::assertSame(12, $page->retryAfter);
        self::assertSame('Rate limited.', $page->error);
    }

    public function testGetListFollowsTheJsonNextUrl(): void
    {
        $http = new FakeHttp();
        $http->script[] = [
            'status' => 200,
            'headers' => [],
            'body' => (string) json_encode([
                'items' => [['id' => 1]],
                '_links' => ['next' => ['href' => 'https://makers.example/_api/projects?ID:gt=1']],
            ]),
        ];
        $http->script[] = [
            'status' => 200,
            'headers' => [],
            'body' => (string) json_encode(['items' => [['id' => 2]]]),
        ];

        $items = (new Client('app.bobuild.com', 'secret', $http))->getList('/projects');

        self::assertSame([1, 2], array_column($items, 'id'));
        self::assertSame('https://makers.example/_api/projects?ID:gt=1', $http->requests[1]['url']);
    }

    public function testGetListThrowsTheStatusOn429(): void
    {
        $http = new FakeHttp();
        $http->script[] = [
            'status' => 429,
            'headers' => ['retry-after' => '5'],
            'body' => '',
        ];

        try {
            (new Client('app.bobuild.com', 'secret', $http))->getList('/projects');
            self::fail('expected an API exception');
        } catch (ApiException $e) {
            self::assertSame(429, $e->status);
            self::assertSame(5, $e->retryAfter);
            self::assertSame('API call failed with status: 429', $e->getMessage());
        }
    }
}
