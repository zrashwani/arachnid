<?php

declare(strict_types=1);

namespace Arachnid;

use GuzzleHttp\Psr7\Uri as GuzzleUri;
use GuzzleHttp\Psr7\UriResolver;

/**
 * Link object for url to crawl
 */
class Link extends GuzzleUri
{
    private const STOP_LINK_PATTERNS = [
        '@^javascript\:.*$@i',
        '@^mailto\:.*@i',
        '@^tel\:.*@i',
        '@^skype\:.*@i',
        '@^fax\:.*@i',
    ];

    /** original url as found in the page */
    private string $originalUrl;

    /** parent link which this was crawled from */
    private ?Link $parentLink;

    /** @var array<string, mixed> */
    private array $metaInfo = [];

    private ?int $statusCode = null;

    private ?string $status = null;

    private ?string $contentType = null;

    private int $crawlDepth;

    private bool $shouldVisit = true;

    private int|string|null $errorInfo = null;

    public function __construct(string $uri = '', ?Link $parentLink = null)
    {
        $this->originalUrl = $uri;
        $this->parentLink = $parentLink;
        if (str_starts_with($uri, '//') && $parentLink !== null) {
            $uri = $parentLink->getScheme() . ':' . $uri;
        }
        $this->crawlDepth = $parentLink !== null ? $parentLink->getCrawlDepth() + 1 : 0;
        parent::__construct($uri);
    }

    public function getParentLink(): ?Link
    {
        return $this->parentLink;
    }

    public function setStatusCode(int|string|null $statusCode): static
    {
        $this->statusCode = $statusCode === null ? null : (int) $statusCode;
        return $this;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function setStatus(?string $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setContentType(?string $contentType): static
    {
        $this->contentType = $contentType;
        return $this;
    }

    public function getContentType(): ?string
    {
        return $this->contentType;
    }

    public function getCrawlDepth(): int
    {
        return $this->crawlDepth;
    }

    public function setErrorInfo(int|string|null $errorInfo): static
    {
        $this->errorInfo = $errorInfo;
        return $this;
    }

    public function getErrorInfo(): int|string|null
    {
        return $this->errorInfo;
    }

    public function getOriginalUrl(): string
    {
        return $this->originalUrl;
    }

    public function setAsShouldVisit(bool $value = true): static
    {
        $this->shouldVisit = $value;
        return $this;
    }

    public function shouldNotVisit(): bool
    {
        return $this->shouldVisit === false;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetaInfoArray(): array
    {
        return $this->metaInfo;
    }

    public function getMetaInfo(string $name): mixed
    {
        return $this->metaInfo[$name] ?? null;
    }

    public function setMetaInfo(string $name, mixed $value): static
    {
        $this->metaInfo[$name] = $value;
        return $this;
    }

    public function addMetaInfo(string $name, mixed $value): static
    {
        $this->metaInfo[$name][] = $value;
        return $this;
    }

    public function getParentUrl(): ?string
    {
        return $this->parentLink?->getAbsoluteUrl();
    }

    /**
     * converting nodeUrl to absolute Url form
     */
    public function getAbsoluteUrl(bool $withFragment = true): string
    {
        if ($this->isCrawlable() === false && $this->getFragment() === '') {
            return $this->getOriginalUrl();
        }

        $newUri = $this->parentLink !== null
            ? UriResolver::resolve($this->parentLink, $this)
            : $this;

        return GuzzleUri::composeComponents(
            $newUri->getScheme(),
            $newUri->getAuthority(),
            $newUri->getPath(),
            $newUri->getQuery(),
            $withFragment === true ? $this->getFragment() : ''
        );
    }

    /**
     * Is a given URL crawlable?
     */
    public function isCrawlable(): bool
    {
        if ($this->getPath() === '' && $this->parentLink !== null && $this->parentLink->getPath() === '') {
            return false;
        }

        foreach (self::STOP_LINK_PATTERNS as $pattern) {
            if (preg_match($pattern, $this->getOriginalUrl()) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Is URL external to the page it was found on?
     */
    public function isExternal(): bool
    {
        if ($this->parentLink === null) { // parentLink is null in case of baseUrl
            return false;
        }

        return $this->getHost() !== '' && $this->getHost() !== $this->parentLink->getHost();
    }

    public function getComputedPath(): string
    {
        if (!$this->isCrawlable() || $this->isExternal()) {
            return $this->getOriginalUrl();
        }
        return $this->removeDotsFromPath();
    }

    public function __toString(): string
    {
        return $this->originalUrl;
    }

    /**
     * check if the link's status code can be crawled or not
     */
    public function checkCrawlableStatusCode(): bool
    {
        $statusCode = $this->getStatusCode();
        return !($statusCode >= 400 && $statusCode <= 599);
    }

    /**
     * remove dots from uri
     */
    protected function removeDotsFromPath(): string
    {
        $newUri = $this->parentLink !== null
            ? UriResolver::resolve($this->parentLink, $this)
            : $this;

        return UriResolver::removeDotSegments($newUri->getPath());
    }
}
