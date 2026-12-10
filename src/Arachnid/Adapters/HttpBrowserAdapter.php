<?php

declare(strict_types=1);

namespace Arachnid\Adapters;

use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Plain HTTP crawling adapter backed by Symfony BrowserKit's HttpBrowser
 * (the successor of the abandoned fabpot/goutte package).
 */
class HttpBrowserAdapter implements CrawlingAdapterInterface
{
    private HttpBrowser $client;

    /**
     * @param array<string, mixed> $options options passed to Symfony HttpClient::create()
     */
    public function __construct(array $options = [])
    {
        $this->client = new HttpBrowser(HttpClient::create($options));
        $this->client->followRedirects();
    }

    public function requestPage(string $url): Crawler
    {
        return $this->client->request('GET', $url);
    }

    public function getClient(): HttpBrowser
    {
        return $this->client;
    }
}
