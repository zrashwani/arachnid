<?php

declare(strict_types=1);

namespace Arachnid;

use Illuminate\Support\Collection;

/**
 * LinksCollection
 * class to get simple statistics about links
 *
 * @extends Collection<array-key, mixed>
 */
class LinksCollection extends Collection
{
    /**
     * getting links in specific depth
     */
    public function filterByDepth(int $depth): static
    {
        return $this->filter(fn (Link $link): bool => $link->getCrawlDepth() === $depth)
            ->map(fn (Link $link): array => [
                'source_page' => $link->getParentUrl(),
                'link' => $link->getAbsoluteUrl(),
            ]);
    }

    /**
     * getting broken links: links that were requested and answered with a 4xx/5xx status
     * (including links at the max crawl depth, which are only header-checked)
     * @param bool $showSummaryInfo if set to true, it will return only status_code and source page
     */
    public function getBrokenLinks(bool $showSummaryInfo = false): static
    {
        $brokenLinks = $this->filter(
            fn (Link $link): bool => $link->getStatusCode() !== null // exclude links never requested
                && $link->checkCrawlableStatusCode() === false
        );

        if ($showSummaryInfo === false) {
            return $brokenLinks;
        }

        return $brokenLinks->map(fn (Link $link): array => [
            'source_page' => $link->getParentUrl(),
            'link' => $link->getAbsoluteUrl(),
            'status_code' => $link->getStatusCode(),
        ]);
    }

    /**
     * getting links grouped by depth of first traversing
     */
    public function groupLinksByDepth(): static
    {
        $finalItems = [];
        $this->each(function (Link $linkObj, $uri) use (&$finalItems): void {
            $finalItems[$linkObj->getCrawlDepth()][$uri] = [
                'link' => $linkObj->getAbsoluteUrl(),
                'source_page' => $linkObj->getParentUrl(),
            ];
        });

        ksort($finalItems);
        return static::make($finalItems);
    }

    /**
     * getting links organized by source page as following:
     * [ "source_page1" => [children links], "source_page2" => [children_links], ...]
     */
    public function groupLinksGroupedBySource(): static
    {
        return $this->map(fn (Link $linkObj): array => [
            'link' => $linkObj->getAbsoluteUrl(),
            'source_link' => $linkObj->getParentUrl(),
        ])
            ->unique('link')
            ->groupBy('source_link');
    }

    /**
     * getting external links found in collection
     */
    public function getExternalLinks(): static
    {
        return $this->filter(fn (Link $linkObj): bool => $linkObj->isExternal());
    }
}
