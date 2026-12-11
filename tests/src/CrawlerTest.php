<?php

namespace Arachnid;

use Arachnid\Adapters\CrawlingFactory;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

use Symfony\Component\Panther\Client as PantherClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\HttpBrowser;

class CrawlerTest extends TestCase
{
    public static string $baseTestUrl;

    private static function testPort(): int
    {
        return (int) (getenv('ARACHNID_TEST_PORT') ?: 9001);
    }

    /** @var resource|null PHP built-in web server serving tests/data */
    private static $webServer = null;

    public static function setUpBeforeClass(): void
    {
        self::$baseTestUrl = 'http://127.0.0.1:' . self::testPort();
        self::startWebServer();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$webServer !== null) {
            proc_terminate(self::$webServer);
            proc_close(self::$webServer);
            self::$webServer = null;
        }
    }

    /**
     * start `php -S` for the test pages; no dependency on symfony/panther, so the
     * suite also runs when Panther is not installed
     */
    private static function startWebServer(): void
    {
        $port = self::testPort();
        if (@fsockopen('127.0.0.1', $port) !== false) {
            throw new \RuntimeException("Port $port is already in use; set ARACHNID_TEST_PORT to a free port.");
        }

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        self::$webServer = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../data', __DIR__ . '/../router.php'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes
        );

        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('127.0.0.1', $port) !== false) {
                return;
            }
            usleep(50_000);
        }
        throw new \RuntimeException("Test web server did not start on port $port.");
    }

    /**
     * test crawling remote file, ex. google.com
     */
    #[Group('network')]
    public function testRemoteFile()
    {
        $url = 'https://www.google.com/';
        $crawler = new Crawler($url, 1);
        $crawler->traverse();
        $links = $crawler->getLinks();
        $this->assertInstanceOf(Adapters\HttpBrowserAdapter::class, $crawler->getScrapClient());
        $this->assertInstanceOf(HttpBrowser::class, $crawler->getScrapClient()->getClient());

        /*@var $link Link */
        $mainLink = $links[$url];
        $this->assertInstanceOf(Link::class, $mainLink);
        $this->assertEquals(200, $mainLink->getStatusCode(), $url.' shall be 200 ok');
        $this->assertEquals('OK', $mainLink->getStatus(), $url.' shall be 200 ok');
        $this->assertGreaterThan(3, count($links));
    }
        
    /**
     * test scrapping chrome scrapping client
     */
    #[Group('headless')]
    public function testSetScrapClient()
    {
        $crawler = new Crawler('index', 1);
        $crawler->setScrapClient(CrawlingFactory::create(
            CrawlingFactory::TYPE_HEADLESS_BROWSER
        ));
        $this->assertInstanceOf(
            PantherClient::class,
            $crawler->getScrapClient()->getClient()
        );
        
        //test enable headless browser mode function
        $crawler2 = new Crawler('index', 1);
        $crawler2->enableHeadlessBrowserMode();
        $this->assertInstanceOf(
            PantherClient::class,
            $crawler2->getScrapClient()->getClient()
        );
    }

    /**
     * test crawling non-existent page
     */
    public function testFileNotExist()
    {
        $crawler = new Crawler(self::$baseTestUrl.'/test.html', 1); //non existing url/path

        $crawler->traverse();
        $links = $crawler->getLinks();
        $this->assertArrayHasKey(self::$baseTestUrl.'/test.html', $links);
        
        $mainLink = $links[self::$baseTestUrl.'/test.html'];
        $this->assertInstanceOf(
            Link::class,
            $mainLink,
            'entry must be instance of Link class'
        );
        $this->assertEquals(
            $mainLink->getStatusCode(),
            404,
            'status code must be 404, given: '.$mainLink->getStatusCode()
        );
        $this->assertEquals(
            $mainLink->getStatus(),
            'Not Found',
            'status code must be 404, given: '.$mainLink->getStatusCode()
        );
    }

    /**
     * test crawling one level pages
     */
    public function testScrapperClient1Level()
    {
        $filePath = self::$baseTestUrl.'/index.html';
        $crawler = new Crawler($filePath, 1); //non existing url/path
        $crawler->traverse();
     
        $links = $crawler->getLinks();
     
        $this->assertEquals(
            200,
            $links[$filePath]->getStatusCode(),
            $filePath.' shall be 200 ok'
        );
        $this->assertEquals(7, count($links)); //7 after normalizing fragments
    }

    /**
     * test crawling two levels pages
     */
    public function testScrapperClient2Level()
    {
        $filePath = self::$baseTestUrl.'/index.html';
        $crawler = new Crawler($filePath, 2);
        $crawler->traverse();
        $links = $crawler->getLinks();
        $this->assertEquals(200, $links[$filePath]->getStatusCode());
        $this->assertCount(12, $links);
    }

    /**
     * test crawling three levels pages
     */
    public function testScrapperClient3Level()
    {
        $filePath = self::$baseTestUrl.'/index.html';
        $crawler = new Crawler($filePath, 6);
                
        $logger = new Logger('crawling logger');
        $logger->pushHandler(new StreamHandler(sys_get_temp_dir().'/crawler.log'));
        $crawler->setLogger($logger);
        $crawler->traverse();

        $links = $crawler->getLinks();

        $this->assertEquals(200, $links[$filePath]->getStatusCode());
        $this->assertGreaterThan(8, count($links));
        
        $this->assertArrayHasKey('http://facebook.com', $links);
        $this->assertArrayHasKey(self::$baseTestUrl.'/sub_dir/level2-3.html', $links);
        
        $this->assertEquals(200, $links[self::$baseTestUrl.'/sub_dir/level2-3.html']->getStatusCode());
        $this->assertEquals(200, $links[self::$baseTestUrl.'/sub_dir/level3-1.html']->getStatusCode());
        $this->assertEquals(200, $links[self::$baseTestUrl.'/sub_dir/level4-1.html']->getStatusCode());
        $this->assertEquals(200, $links[self::$baseTestUrl.'/sub_dir/level5-1.html']->getStatusCode());
    }

    /**
     * test broken links
     */
    public function testBrokenLink()
    {
        $filePath = self::$baseTestUrl.'/sub_dir/level1-3.html2';
        $crawler = new Crawler($filePath, 2); //non existing url/path
        $crawler->traverse();

        $links = $crawler->getLinks();
        $this->assertEquals(404, $links[$filePath]->getStatusCode());
        
        $collection = new LinksCollection($links);
        $this->assertEquals(1, $collection->getBrokenLinks()->count());
    }
        
    /**
     * test broken links
     */
    #[Group('network')]
    public function testBrokenExternalLink()
    {
        $filePath = self::$baseTestUrl.'/broken-external-links.html';
        $crawler = new Crawler($filePath, 2); //non existing url/path
        $crawler->traverse();

        $links = $crawler->getLinks();
        $this->assertEquals(200, $links[$filePath]->getStatusCode());
        
        $collection = new LinksCollection($links);
        $broken = $collection->getBrokenLinks()->keys()->all();
        sort($broken);
        // depth 1: links on this page; depth 2: broken links on filter1.html (max depth)
        $this->assertSame([
            self::$baseTestUrl.'/dont-visit-url',
            self::$baseTestUrl.'/filter1-broken.html',
            self::$baseTestUrl.'/sub_dir/level1-3.html',
            'http://broken-site.invalid/',
        ], $broken);
    }

    /**
     * broken links at the max crawl depth are only header-checked, but must still be reported
     */
    public function testBrokenLinksAtMaxDepth()
    {
        $filePath = self::$baseTestUrl.'/broken-last-depth.html';
        $links = (new Crawler($filePath, 1))->traverse()->getLinks();

        $broken = (new LinksCollection($links))->getBrokenLinks();
        $this->assertCount(2, $broken);
        $this->assertArrayHasKey(self::$baseTestUrl.'/missing-page.html', $broken->all());
        $this->assertArrayHasKey(self::$baseTestUrl.'/sub_dir/also-missing.html', $broken->all());

        // never-requested links (mailto:) are not broken
        $this->assertArrayHasKey('mailto:someone@example.com', $links);
        $this->assertArrayNotHasKey('mailto:someone@example.com', $broken->all());

        $summary = (new LinksCollection($links))->getBrokenLinks(true);
        $this->assertSame(404, $summary[self::$baseTestUrl.'/missing-page.html']['status_code']);
    }

    /**
     * the filter callback also applies at the max depth: rejected links are not requested,
     * not returned by getLinks() and not reported as broken
     */
    public function testFilterAppliesAtMaxDepth()
    {
        $testHandler = new \Monolog\Handler\TestHandler();
        $filePath = self::$baseTestUrl.'/broken-last-depth.html';

        $links = (new Crawler($filePath, 1))
            ->setLogger(new Logger('test logger', [$testHandler]))
            ->filterLinks(fn (Link $link): bool => !str_contains((string) $link, 'also-missing'))
            ->traverse()
            ->getLinks();

        $this->assertArrayNotHasKey(self::$baseTestUrl.'/sub_dir/also-missing.html', $links);
        $this->assertTrue($testHandler->hasRecordThatMatches('/skipping.+also-missing\.html.+filter criteria/', Level::Info));

        // links checked at the max depth stay in getLinks() when a filter is set
        $this->assertSame(200, $links[self::$baseTestUrl.'/filter1.html']->getStatusCode());

        $broken = (new LinksCollection($links))->getBrokenLinks();
        $this->assertSame([self::$baseTestUrl.'/missing-page.html'], $broken->keys()->all());
    }


    /**
     * test filtering links callback
     */
    #[Group('network')]
    public function testfilterCallbackForSubdomain()
    {
        $logger = new Logger('crawler logger');
        $logger->pushHandler(new StreamHandler(sys_get_temp_dir().'/crawler.log'));
            
        $client = new Crawler('https://github.com/blog/', 2);
            
        $links = $client->setLogger($logger)
                    ->filterLinks(function ($link) {
                        return (bool)preg_match('/.*\/blog.*$/u', $link); //crawling only blog links
                    })
                    ->traverse()
                    ->getLinks();
            
        foreach ($links as $linkObj) {
            /*@var $linkObj Link*/
            $this->assertTrue(preg_match('/.*\/blog.*$/u', $linkObj->getAbsoluteUrl()) === 1);
        }
        
        $testHandler = new \Monolog\Handler\TestHandler();
        $logger2 = new Logger('crawler logger');
        $logger2->pushHandler($testHandler);
        
        
        $filePath = self::$baseTestUrl.'/index.html';
        $crawler2 = new Crawler($filePath, 3);
        $crawler2
                ->setLogger($logger2)
                ->filterLinks(function ($link) {
                    return strpos($link, 'level1-2.html')===false;
                })
                ->traverse();
        
        $this->assertTrue($testHandler->hasRecordThatMatches(
            '/.*(skipping.+level1-2.html).*/',
            Level::Info
        ));
    }
        
    /**
     * test filtering links callback 2
     */
    public function testfilterCallbackForUrlPattern()
    {
        $logger = new Logger('crawler logger');
        $logger->pushHandler(new StreamHandler(sys_get_temp_dir().'/crawler.log'));
        
        $client = new Crawler(self::$baseTestUrl.'/filter1.html', 4);
            
        $client->setLogger($logger)
           ->filterLinks(function ($link) {
               return strpos((string)$link, 'dont-visit')===false; // prevent any link containing dont-visit in url
           })->traverse();
        $links = $client->getLinks();
        
        $this->assertGreaterThan(2, count($links));
        foreach ($links as $linkObj) {
            /*@var $linkObj Link*/
            $this->assertFalse(preg_match('/.*dont\-visit.*/U', $linkObj->getAbsoluteUrl()) === 1);
        }
    }
        
    /**
     * test crawling one level pages
     */
    public function testMetaInfo()
    {
        $filePath = self::$baseTestUrl.'/index.html';
        $crawler = new Crawler($filePath, 1);
        $crawler->traverse();
        $links = $crawler->getLinks();
                
        /*@var $mainLink Link*/
        $mainLink = $links[$filePath];
        $this->assertEquals(200, $mainLink->getStatusCode(), $filePath.' shall be 200 ok');
        
        $this->assertEquals('Main Page', $mainLink->getMetaInfo('title'));
        $this->assertEquals('meta description for main page', $mainLink->getMetaInfo('metaDescription'));
        $this->assertEquals('keywords1, keywords2', $mainLink->getMetaInfo('metaKeywords'));
    }
    
    /**
     * testing depth functionality
     */
    public function testFilterByDepth()
    {
        $filePath = self::$baseTestUrl.'/index.html';
        $crawler = new Crawler($filePath, 3);
        $crawler->traverse();
        $links = $crawler->getLinks();
        
        $collection = new LinksCollection($links);
        $depth1Links = $collection->filterByDepth(1);
        $depth2Links = $collection->filterByDepth(2);
        
        $this->assertEquals(6, $depth1Links->count());
        //ignoring already traversed links in previous levels
        $this->assertEquals(5, $depth2Links->count());
    }
    
    public function testGroupLinksByDepth()
    {
        $filePath = self::$baseTestUrl.'/index.html';
        $crawler = new Crawler($filePath, 6);
        $crawler->traverse();
        $links = $crawler->getLinks();
        
        $collection = new LinksCollection($links);
        $linksByDepth = $collection->groupLinksByDepth();
        
        $this->assertArrayHasKey(5, $linksByDepth);
    }
        
        
    public function testNotVisitUnCrawlableUrl()
    {
        $testHandler = new \Monolog\Handler\TestHandler();
        $logger = new Logger('test logger');
        $logger->pushHandler($testHandler);
        
        $filePath = '/index.html';
        
        $crawler = new Crawler(self::$baseTestUrl.$filePath, 2);
        $crawler->setLogger($logger);
        $crawler->traverse();
        
        $this->assertFalse(
            $testHandler->hasRecordThatMatches(
                '/.*(crawling\stel\:).*/',
                Level::Info
            )
        );
        $this->assertTrue(
            $testHandler->hasRecordThatMatches(
                '/.*(skipping\s"tel\:).*/',
                Level::Info
            )
        );
    }
    
    public function testGroupLinksGroupedBySource()
    {
        $filePath = '/index.html';
        
        $crawler = new Crawler(self::$baseTestUrl.$filePath, 3);
        $crawler->traverse();
        $links = $crawler->getLinks();
        
        $collection = new LinksCollection($links);
        $linksBySource = $collection->groupLinksGroupedBySource();
        
        $this->assertArrayHasKey(self::$baseTestUrl.'/sub_dir/level3-1.html', $linksBySource);
        $this->assertArrayHasKey(self::$baseTestUrl.'/level1-1.html', $linksBySource);
        
        $this->assertEquals(1, count($linksBySource[self::$baseTestUrl.'/sub_dir/level3-1.html']));
        $this->assertEquals(2, count($linksBySource[self::$baseTestUrl.'/level1-1.html']));
    }

    
    #[Group('network')]
    public function testNotResolvedUrl()
    {
        $nonFoundUrl = 'http://non-existing-url.com';
        $crawler = new Crawler($nonFoundUrl);
        $links = $crawler->traverse()
                ->getLinks();
        
        $this->assertEquals(404, $links[$nonFoundUrl]->getStatusCode());
    }
    
    #[Group('headless')]
    public function testImageLinkWithHeadlessMode()
    {
        $filePath = '/testWithImage.html';
        $crawler = new Crawler(self::$baseTestUrl.$filePath, 3);
        $links = $crawler->enableHeadlessBrowserMode()
                ->traverse()
                ->getLinks();
        $basePageLink = self::$baseTestUrl.$filePath;
        $this->assertArrayHasKey($basePageLink, $links);
        $this->assertEmpty($links[$basePageLink]->getErrorInfo(), 
                "Error info not empty, actual ".$links[$basePageLink]->getErrorInfo());
        
        $bigImageLink = self::$baseTestUrl.'/images/php-large.png';
        $this->assertArrayHasKey($bigImageLink, $links);
        /*@var $imageLink Link*/
        $imageLink = $links[$bigImageLink];
        $this->assertEquals($imageLink->getContentType(), 'image/png');
    }
    
    public function testGetLinksArray()
    {
        $filePath = '/testWithImage.html';
        $crawler = new Crawler(self::$baseTestUrl.$filePath, 3);
        $crawler->traverse();
        $links = $crawler->getLinksArray();
        
        $this->assertArrayHasKey(self::$baseTestUrl.'/testWithImage.html', $links);
        $this->assertArrayHasKey(self::$baseTestUrl.'/images/php-large.png', $links);
        $this->assertArrayHasKey('contentType', $links[self::$baseTestUrl.'/images/php-large.png']);
        $this->assertArrayHasKey('statusCode', $links[self::$baseTestUrl.'/images/php-large.png']);
        
        $this->assertEquals(200, $links[self::$baseTestUrl.'/images/php-large.png']['statusCode']);
        $this->assertEquals('image/png', $links[self::$baseTestUrl.'/images/php-large.png']['contentType']);
    }
    
    public function testInvalidCrawlingAdapter()
    {
        $this->expectException(\RuntimeException::class);
        
        $crawler = new Crawler('index', 1);
        $crawler->setScrapClient(CrawlingFactory::create('Invalid mode'));
    }

    #[Group('headless')]
    public function testJavascriptBasedSite()
    {
        // links on this page only exist after its JavaScript runs
        $filePath = self::$baseTestUrl.'/javascript-links.html';

        $httpLinks = (new Crawler($filePath, 1))->traverse()->getLinksArray();
        $this->assertArrayNotHasKey(self::$baseTestUrl.'/level1-1.html', $httpLinks);

        $links = (new Crawler($filePath, 1))->enableHeadlessBrowserMode()->traverse()->getLinksArray();
        $this->assertGreaterThan(3, count($links));
        $this->assertArrayHasKey(self::$baseTestUrl.'/level1-1.html', $links);
        $this->assertArrayHasKey(self::$baseTestUrl.'/canonical-link.html', $links);
    }
    
    #[Group('headless')]
    #[Group('network')]
    public function testJavascriptBased404()
    {
        $url = 'https://www.teradata.com/404-for-page';
        $crawler = new Crawler($url, 1);
        $links = $crawler->enableHeadlessBrowserMode()
                ->traverse()
                ->getLinksArray();
        $this->assertEquals(404, $links[$url]['statusCode']);
    }
    
    #[Group('headless')]
    public function testJavascriptContentType()
    {
        $filePath = '/images/php-large.png';
        $crawler = new Crawler(self::$baseTestUrl.$filePath, 3);
        $links = $crawler->enableHeadlessBrowserMode()
                         ->traverse()
                         ->getLinksArray();
        
        $this->assertEquals(200, $links[self::$baseTestUrl.'/images/php-large.png']['statusCode']);
        $this->assertEquals('image/png', $links[self::$baseTestUrl.'/images/php-large.png']['contentType']);
    }

    public function testIncludeVisitedPagesOnly()
    {
        $filePath = '/index.html';
        $crawler = new Crawler(self::$baseTestUrl.$filePath, 1);
        $links = $crawler->traverse()
                         ->getLinksArray(true);
        
        $this->assertEquals(count($links), 1);
    }
    
    public function testCanonicalLink()
    {
        $filePath = '/canonical-link.html';
        $crawler = new Crawler(self::$baseTestUrl.$filePath, 1);
        $links = $crawler->traverse()
                         ->getLinksArray(true);
        
        $this->assertEquals('http://zrashwani.com/', $links[self::$baseTestUrl.$filePath]['metaInfo']['canonicalLink']);
    }
}
