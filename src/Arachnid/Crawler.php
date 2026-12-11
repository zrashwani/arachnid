<?php

declare(strict_types=1);

namespace Arachnid;

use Arachnid\Adapters\CrawlingAdapterInterface;
use Arachnid\Adapters\CrawlingFactory;
use Arachnid\Adapters\PantherChromeAdapter;
use Arachnid\Exceptions\MissingDependencyException;
use Arachnid\Exceptions\InvalidUrlException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\DomCrawler\Crawler as DomCrawler;

/**
 * Crawler
 *
 * This class will crawl all unique internal links found on a given website
 * up to a specified maximum page depth.
 *
 * This library is based on the original blog post by Zeid Rashwani here:
 *
 * <https://web.archive.org/web/20210803063511/http://zrashwani.com/simple-web-spider-php-goutte/>
 *
 * Josh Lockhart adapted the original blog post's code (with permission)
 * for Composer and Packagist and updated the syntax to conform with
 * the PSR-2 coding standard.
 *
 * @package Crawler
 * @author  Josh Lockhart <https://github.com/codeguy>
 * @author  Zeid Rashwani <https://github.com/zrashwani>
 */
class Crawler
{
    public const HTML_CONTENT_TYPE = 'text/html';

    /**
     * Scrap client used for crawling the files, can be either the HTTP browser or Panther chrome headless browser
     */
    protected ?CrawlingAdapterInterface $scrapClient = null;

    /**
     * The base URL from which the crawler begins crawling
     */
    protected Link $baseUrl;

    /**
     * The max depth the crawler will crawl
     */
    protected int $maxDepth;

    /**
     * Array of links (and related data) found by the crawler
     * @var array<string, Link>
     */
    protected array $visitedLinks = [];

    /**
     * queue of links to visit
     * @var \SplQueue<Link>
     */
    protected \SplQueue $linksToVisit;

    /**
     * callable for filtering specific links and prevent crawling others
     * @var (callable(Link): bool)|null
     */
    protected $filterCallback = null;

    /**
     * logger used by the crawler
     */
    protected ?LoggerInterface $logger = null;

    /**
     * configuration for scrapping client
     * @var array<string, mixed>
     */
    private array $config;

    /**
     * use headless browser crawler
     */
    private bool $headlessBrowserEnabled = false;

    /**
     * Links' container
     * @var array<string, Link>
     */
    private array $links = [];

    /**
     * URLs rejected by the filter callback (never requested)
     * @var array<string, true>
     */
    private array $filteredOutUrls = [];

    /**
     * @param string $baseUrl base url to be crawled
     * @param int $maxDepth depth of links to be crawled
     * @param array<string, mixed> $config scrapping client extra options
     */
    public function __construct(string $baseUrl, int $maxDepth = 3, array $config = [])
    {
        $this->baseUrl = new Link($baseUrl);
        $this->maxDepth = $maxDepth;
        $this->config = $config;
        $this->linksToVisit = new \SplQueue();
    }

    /**
     * Initiate the crawl
     */
    public function traverse(?Link $link = null): static
    {
        $link ??= $this->baseUrl;

        $this->linksToVisit = new \SplQueue();
        $this->linksToVisit->enqueue($link);

        while (!$this->linksToVisit->isEmpty()) {
            /** @var Link $currLink */
            $currLink = $this->linksToVisit->dequeue();
            $currUrl = $currLink->getAbsoluteUrl(false);
            if (isset($this->visitedLinks[$currUrl])) {
                continue;
            }
            if ($currLink->getCrawlDepth() >= $this->maxDepth && $currLink->isCrawlable()) {
                // if link is at or beyond max crawl depth, just check
                // the headers (to see if it is broken or not) and don't traverse;
                // links rejected by the filter callback are not requested at all
                if ($this->passesFilter($currLink)) {
                    $this->fillHeaderInfo($currLink);
                } else {
                    $this->filteredOutUrls[$currUrl] = true;
                    $this->log(LogLevel::INFO, 'skipping "' . $currUrl . '" url not matching filter criteria', [
                        'depth' => $currLink->getCrawlDepth(),
                    ]);
                }
                $currLink->setAsShouldVisit(false);
            } else {
                $this->traverseSingle($currLink);
            }
            $this->visitedLinks[$currUrl] = $currLink;
        }

        return $this;
    }

    /**
     * Get links (and related data) found by the crawler
     * @return array<string, Link>
     */
    public function getLinks(): array
    {
        // links rejected by the filter callback are left out; links that were only
        // header-checked (max depth) or not crawlable (mailto:, tel:, ...) are kept
        return array_diff_key($this->visitedLinks, $this->filteredOutUrls);
    }

    /**
     * get links information as array
     * @return array<string, array<string, mixed>>
     */
    public function getLinksArray(bool $includeOnlyVisited = false): array
    {
        $links = $this->getLinks();

        if ($includeOnlyVisited === true) {
            $links = array_filter($links, fn (Link $linkObj): bool => $linkObj->shouldNotVisit() === false);
        }

        return array_map(fn (Link $link): array => [
            'fullUrl' => $link->getAbsoluteUrl(),
            'uri' => $link->getPath(),
            'metaInfo' => $link->getMetaInfoArray(),
            'parentLink' => $link->getParentUrl(),
            'statusCode' => $link->getStatusCode(),
            'status' => $link->getStatus(),
            'contentType' => $link->getContentType(),
            'errorInfo' => $link->getErrorInfo(),
            'crawlDepth' => $link->getCrawlDepth(),
            'isExternal' => $link->isExternal(),
        ], $links);
    }

    /**
     * Crawl single URL
     */
    protected function traverseSingle(Link $linkObj): void
    {
        $depth = $linkObj->getCrawlDepth();
        $fullUrl = $linkObj->getAbsoluteUrl(false);
        $this->links[$fullUrl] = $linkObj;
        if ($linkObj->shouldNotVisit() === true) {
            return;
        }
        if ($linkObj->isCrawlable() === false) {
            $linkObj->setAsShouldVisit(false);
            $this->log(LogLevel::INFO, 'skipping "' . $fullUrl . '" not crawlable link', ['depth' => $depth]);
            return;
        }

        $filterLinks = $this->filterCallback;
        if (!$this->passesFilter($linkObj)) {
            $linkObj->setAsShouldVisit(false);
            $this->filteredOutUrls[$fullUrl] = true;
            $this->log(
                LogLevel::INFO,
                'skipping "' . $fullUrl . '" url not matching filter criteria',
                ['depth' => $depth]
            );
            return;
        }

        try {
            $this->log(LogLevel::INFO, 'crawling ' . $fullUrl . ' in process', ['depth' => $depth]);

            $this->fillHeaderInfo($linkObj);

            if ($linkObj->checkCrawlableStatusCode() === true) {
                $this->fillSingleLinkInfo($linkObj);
            }
        } catch (\Throwable $e) {
            if ($filterLinks !== null && $filterLinks($linkObj) === false) {
                $this->log(LogLevel::INFO, $linkObj . ' skipping broken link not matching filter criteria');
            } else {
                $linkObj->setStatusCode(500);
                $linkObj->setErrorInfo($e->getMessage());
                $this->log(LogLevel::ERROR, $fullUrl . ' broken link detected code=' . $e->getCode());
            }
        }
    }

    /**
     * whether the link is accepted by the filter callback (always true without one)
     */
    protected function passesFilter(Link $linkObj): bool
    {
        return $this->filterCallback === null || ($this->filterCallback)($linkObj) !== false;
    }

    /**
     * create and configure client used for scrapping
     * it will configure the plain HTTP browser by default
     */
    public function getScrapClient(): CrawlingAdapterInterface
    {
        if ($this->scrapClient === null) {
            $type = $this->headlessBrowserEnabled
                ? CrawlingFactory::TYPE_HEADLESS_BROWSER
                : CrawlingFactory::TYPE_HTTP_CLIENT;
            $this->setScrapClient(CrawlingFactory::create($type, $this->config));
        }
        return $this->scrapClient;
    }

    /**
     * set custom scrap client
     */
    public function setScrapClient(CrawlingAdapterInterface $client): static
    {
        $this->scrapClient = $client;
        return $this;
    }

    /**
     * enable headless browser by using chrome client in the background
     * @throws MissingDependencyException when the optional symfony/panther package is not installed
     */
    public function enableHeadlessBrowserMode(): static
    {
        PantherChromeAdapter::assertAvailable(); // fail early, before any crawling
        $this->headlessBrowserEnabled = true;
        return $this;
    }

    /**
     * set callback to filter links by specific criteria
     * @param callable(Link): bool $filterCallback
     */
    public function filterLinks(callable $filterCallback): static
    {
        $this->filterCallback = $filterCallback;
        return $this;
    }

    /**
     * Extract links information from url
     */
    public function extractLinksInfo(DomCrawler $crawler, Link $pageLink): void
    {
        $crawler->filter('a')->each(function (DomCrawler $node) use ($pageLink): void {
            $nodeText = trim($node->html());
            $href = $node->attr('href');
            if ($href === null || $href === '') {
                return;
            }
            $pageLinkClone = new Link(
                $pageLink->getAbsoluteUrl(false),
                $pageLink->getParentLink()
            );
            $nodeLink = new Link($href, $pageLinkClone);
            $nodeLink->addMetaInfo('linksText', $nodeText);
            if (!isset($this->visitedLinks[$nodeLink->getAbsoluteUrl(false)])) {
                $this->linksToVisit->enqueue($nodeLink);
            }
        });
    }

    /**
     * set logger to the crawler
     */
    public function setLogger(?LoggerInterface $logger): static
    {
        $this->logger = $logger;
        return $this;
    }

    protected function fillHeaderInfo(Link $linkObj): void
    {
        try {
            $headers = $this->extractHeaders($linkObj);
            $linkObj->setStatusCode($headers['status-code'] ?? null);
            $linkObj->setStatus($headers['status'] ?? null);
            if (isset($headers['content-type'])) {
                $linkObj->setContentType($headers['content-type']);
            }
        } catch (InvalidUrlException) {
            $linkObj->setStatusCode(404);
            $linkObj->setStatus('Invalid URL');
        }
    }

    protected function fillSingleLinkInfo(Link $linkObj): void
    {
        if (!str_contains((string) $linkObj->getContentType(), self::HTML_CONTENT_TYPE)) {
            return;
        }
        if ($linkObj->isExternal() === false) {
            $crawler = $this->getScrapClient()->requestPage($linkObj->getAbsoluteUrl());
            $this->extractMetaInfo($crawler, $linkObj);
            $this->extractLinksInfo($crawler, $linkObj);
        }
    }

    /**
     * Extract meta title/description/keywords information from url
     */
    protected function extractMetaInfo(DomCrawler $crawler, Link $currentLink): void
    {
        $currentLink->setMetaInfo('title', trim(strip_tags($crawler->filter('title')->html(''))));
        $currentLink->setMetaInfo('metaKeywords', '');
        $currentLink->setMetaInfo('metaDescription', '');

        $crawler->filterXPath('//meta[@name="description"]')->each(
            fn (DomCrawler $node) => $currentLink->setMetaInfo(
                'metaDescription',
                strip_tags($node->attr('content') ?? '')
            )
        );
        $crawler->filterXPath('//meta[@name="keywords"]')->each(
            fn (DomCrawler $node) => $currentLink->setMetaInfo('metaKeywords', trim($node->attr('content') ?? ''))
        );
        $crawler->filterXPath('//link[@rel="canonical"]')->each(
            fn (DomCrawler $node) => $currentLink->setMetaInfo('canonicalLink', trim($node->attr('href') ?? ''))
        );

        foreach (['h1', 'h2'] as $heading) {
            $nodes = $crawler->filter($heading);
            $currentLink->setMetaInfo($heading . 'Count', $nodes->count());
            $currentLink->setMetaInfo($heading . 'Contents', []);
            $nodes->each(function (DomCrawler $node) use ($currentLink, $heading): void {
                $currentLink->addMetaInfo($heading . 'Contents', trim($node->text()));
            });
        }
    }

    /**
     * extract headers array for the link url
     * @return array<string, mixed>
     */
    protected function extractHeaders(Link $linkObj): array
    {
        $absoluteUrl = $linkObj->getAbsoluteUrl();
        if (filter_var($absoluteUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidUrlException("Invalid Url: {$absoluteUrl}");
        }

        // scoped to this request only (previously applied to the global default stream context)
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $headersArrRaw = @get_headers($absoluteUrl, true, $context);

        if ($headersArrRaw === false) {
            throw new InvalidUrlException("cannot get headers for {$absoluteUrl}");
        }

        $headersArr = array_change_key_case($headersArrRaw, CASE_LOWER);
        if (isset($headersArr[0]) && str_contains($headersArr[0], 'HTTP/')) {
            $statusStmt = $headersArr[0];
            $statusParts = explode(' ', $statusStmt, 3);
            $headersArr['status-code'] = (int) ($statusParts[1] ?? 0);
            $headersArr['status'] = trim($statusParts[2] ?? '');
        }
        if (isset($headersArr['content-type']) && is_array($headersArr['content-type'])) {
            $headersArr['content-type'] = end($headersArr['content-type']);
        }

        return $headersArr;
    }

    /**
     * logging activity of the crawler in case logger is associated
     * @param array<string, mixed> $context
     */
    protected function log(string $level, string $message, array $context = []): void
    {
        $this->logger?->log($level, $message, $context);
    }
}
