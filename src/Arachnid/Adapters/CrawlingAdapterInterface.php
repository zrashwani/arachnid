<?php

declare(strict_types=1);

namespace Arachnid\Adapters;

use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\DomCrawler\Crawler;

interface CrawlingAdapterInterface
{
    public function getClient(): AbstractBrowser;

    public function requestPage(string $url): Crawler;
}
