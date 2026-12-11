<?php

declare(strict_types=1);

namespace Arachnid\Adapters;

class CrawlingFactory
{
    public const TYPE_HEADLESS_BROWSER = 1;
    public const TYPE_HTTP_CLIENT = 2;
    /**
     * @deprecated since version 2.1.0, use TYPE_HTTP_CLIENT
     */
    public const TYPE_GOUTTE = 2;

    /**
     * @param array<string, mixed> $options
     */
    public static function create(int|string $type, array $options = []): CrawlingAdapterInterface
    {
        return match ((int) $type) {
            self::TYPE_HEADLESS_BROWSER => new PantherChromeAdapter($options),
            self::TYPE_HTTP_CLIENT => new HttpBrowserAdapter($options),
            default => throw new \RuntimeException("unrecognized crawling type $type"),
        };
    }
}
