# PHP API wrapper for Bobuild apps

This simple module helps you interact with API of apps built with Bobuild. More information is available in the official documentation at https://docs.bobuild.com/advanced/api/

## Installation

```bash
composer require bobuild/client
```

## Usage

```php
use Bobuild\Client;

// Initialize the client
$client = Client::create('yourapp.bobuild.com', 'your-api-token');

$customers = $client->getList('/customers');

// One page at a time. The next URL is used as the server returned it.
$page = $client->getPage('/customers');
// $page->items, $page->next
// A 429 is returned on $page, with $page->retryAfter, instead of thrown.
```
