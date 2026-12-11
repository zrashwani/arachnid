<?php

declare(strict_types=1);

namespace Arachnid\Adapters;

use Arachnid\Exceptions\MissingDependencyException;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Panther\Client as PantherClient;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Headless Chrome adapter. Requires the optional symfony/panther package.
 */
class PantherChromeAdapter implements CrawlingAdapterInterface
{
    private PantherClient $client;

    /**
     * whether symfony/panther is installed
     */
    public static function isAvailable(): bool
    {
        return class_exists(PantherClient::class);
    }

    /**
     * @throws MissingDependencyException when symfony/panther is not installed
     */
    public static function assertAvailable(): void
    {
        if (!self::isAvailable()) {
            throw new MissingDependencyException(
                'Headless browser mode needs the optional "symfony/panther" package. '
                . 'Install it with: composer require symfony/panther'
            );
        }
    }

    /**
     * @param array<string, mixed> $options options passed to Panther's ChromeManager
     * @param string|null $chromeDriverBinary path to chromedriver, auto-detected when null
     */
    public function __construct(array $options = [], ?string $chromeDriverBinary = null)
    {
        self::assertAvailable();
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

    /**
     * @return PantherClient declared as AbstractBrowser so this class can be loaded
     *                       (and report a missing dependency) without symfony/panther
     */
    public function getClient(): AbstractBrowser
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
