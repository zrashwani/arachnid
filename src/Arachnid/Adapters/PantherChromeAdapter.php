<?php

declare(strict_types=1);

namespace Arachnid\Adapters;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Panther\Client as PantherClient;
use Symfony\Component\Process\ExecutableFinder;

class PantherChromeAdapter implements CrawlingAdapterInterface
{
    private PantherClient $client;

    /**
     * @param array<string, mixed> $options options passed to Panther's ChromeManager
     * @param string|null $chromeDriverBinary path to chromedriver, auto-detected when null
     */
    public function __construct(array $options = [], ?string $chromeDriverBinary = null)
    {
        $this->client = PantherClient::createChromeClient(
            $chromeDriverBinary ?? self::findChromeDriverBinary(),
            null,
            $options
        );
    }

    public function requestPage(string $url): Crawler
    {
        return $this->client->request('GET', $url);
    }

    public function getClient(): PantherClient
    {
        return $this->client;
    }

    /**
     * Same lookup as Panther (PATH, ./drivers, ./vendor/bin), but returns an absolute path:
     * Panther's relative "./drivers/chromedriver.exe" cannot be executed by cmd.exe on Windows.
     * Returns null when not found, so Panther reports its usual "binary not found" error.
     */
    private static function findChromeDriverBinary(): ?string
    {
        $binary = (new ExecutableFinder())->find('chromedriver', null, ['./drivers', './vendor/bin']);
        if ($binary === null) {
            return null;
        }
        return realpath($binary) ?: $binary;
    }
}
