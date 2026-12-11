<?php

namespace Arachnid;

use Arachnid\Adapters\CrawlingFactory;
use Arachnid\Adapters\PantherChromeAdapter;
use Arachnid\Exceptions\MissingDependencyException;
use PHPUnit\Framework\TestCase;

/**
 * symfony/panther is optional: the HTTP crawler works without it, and headless
 * mode fails early with an install hint. CI runs this suite with and without Panther.
 */
class OptionalPantherTest extends TestCase
{
    public function testHttpCrawlerNeedsNoPanther()
    {
        $crawler = new Crawler('http://127.0.0.1/', 1);
        $this->assertInstanceOf(Adapters\HttpBrowserAdapter::class, $crawler->getScrapClient());
    }

    public function testHeadlessModeWithoutPantherThrowsHelpfulError()
    {
        if (PantherChromeAdapter::isAvailable()) {
            $this->markTestSkipped('symfony/panther is installed');
        }

        try {
            (new Crawler('http://127.0.0.1/', 1))->enableHeadlessBrowserMode();
            $this->fail('enableHeadlessBrowserMode() should throw without symfony/panther');
        } catch (MissingDependencyException $e) {
            $this->assertStringContainsString('composer require symfony/panther', $e->getMessage());
        }

        $this->expectException(MissingDependencyException::class);
        CrawlingFactory::create(CrawlingFactory::TYPE_HEADLESS_BROWSER);
    }

    public function testHeadlessModeAvailableWithPanther()
    {
        if (!PantherChromeAdapter::isAvailable()) {
            $this->markTestSkipped('symfony/panther is not installed');
        }

        $crawler = (new Crawler('http://127.0.0.1/', 1))->enableHeadlessBrowserMode();
        $this->assertInstanceOf(Crawler::class, $crawler);
    }
}
