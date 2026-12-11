<?php

declare(strict_types=1);

namespace Arachnid;

/**
 * LinksCollection
 * Lightweight, dependency-free collection of crawled links with simple statistics.
 *
 * Works with foreach, count(), array access and json_encode(). To use the full
 * Laravel collection API, wrap it: collect($links->all()).
 *
 * @template TValue
 * @implements \IteratorAggregate<array-key, TValue>
 * @implements \ArrayAccess<array-key, TValue>
 */
class LinksCollection implements \IteratorAggregate, \Countable, \ArrayAccess, \JsonSerializable
{
    /** @var array<array-key, TValue> */
    protected array $items;

    /**
     * @param iterable<array-key, TValue> $items
     */
    final public function __construct(iterable $items = [])
    {
        $this->items = $items instanceof self ? $items->all() : iterator_to_array($items);
    }

    /**
     * @param iterable<array-key, mixed> $items
     */
    public static function make(iterable $items = []): static
    {
        return new static($items);
    }

    // ------------------------------------------------------------ link statistics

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
     * getting links grouped by depth of first traversing:
     * [depth => [uri => ['link' => ..., 'source_page' => ...]], ...]
     */
    public function groupLinksByDepth(): static
    {
        $finalItems = [];
        foreach ($this->items as $uri => $linkObj) {
            $finalItems[$linkObj->getCrawlDepth()][$uri] = [
                'link' => $linkObj->getAbsoluteUrl(),
                'source_page' => $linkObj->getParentUrl(),
            ];
        }

        ksort($finalItems);
        return new static($finalItems);
    }

    /**
     * getting links organized by source page as following:
     * [ "source_page1" => [children links], "source_page2" => [children_links], ...]
     */
    public function groupLinksGroupedBySource(): static
    {
        $groups = [];
        $seen = [];
        foreach ($this->items as $linkObj) {
            $link = $linkObj->getAbsoluteUrl();
            if (isset($seen[$link])) {
                continue;
            }
            $seen[$link] = true;
            $source = (string) $linkObj->getParentUrl();
            $groups[$source][] = ['link' => $link, 'source_link' => $linkObj->getParentUrl()];
        }

        return new static($groups);
    }

    /**
     * getting external links found in collection
     */
    public function getExternalLinks(): static
    {
        return $this->filter(fn (Link $linkObj): bool => $linkObj->isExternal());
    }

    // ------------------------------------------------------------ collection basics

    /**
     * keep items for which the callback returns true (keys are preserved);
     * without a callback, keep truthy items
     * @param (callable(TValue, array-key): bool)|null $callback
     */
    public function filter(?callable $callback = null): static
    {
        return new static($callback === null
            ? array_filter($this->items)
            : array_filter($this->items, $callback, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * transform each item (keys are preserved)
     * @param callable(TValue, array-key): mixed $callback
     */
    public function map(callable $callback): static
    {
        $keys = array_keys($this->items);
        return new static(array_combine($keys, array_map($callback, $this->items, $keys)));
    }

    /**
     * run the callback for each item; return false from it to stop
     * @param callable(TValue, array-key): mixed $callback
     */
    public function each(callable $callback): static
    {
        foreach ($this->items as $key => $item) {
            if ($callback($item, $key) === false) {
                break;
            }
        }
        return $this;
    }

    /**
     * first item (optionally the first one matching the callback), or $default
     * @param (callable(TValue, array-key): bool)|null $callback
     */
    public function first(?callable $callback = null, mixed $default = null): mixed
    {
        foreach ($this->items as $key => $item) {
            if ($callback === null || $callback($item, $key)) {
                return $item;
            }
        }
        return $default;
    }

    public function has(string|int $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    public function keys(): static
    {
        return new static(array_keys($this->items));
    }

    public function values(): static
    {
        return new static(array_values($this->items));
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * @return array<array-key, TValue>
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * items as a plain array, nested collections converted too
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return array_map(fn (mixed $item): mixed => $item instanceof self ? $item->toArray() : $item, $this->items);
    }

    public function count(): int
    {
        return count($this->items);
    }

    /**
     * @return \ArrayIterator<array-key, TValue>
     */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->items[] = $value;
        } else {
            $this->items[$offset] = $value;
        }
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->items[$offset]);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_map(
            fn (mixed $item): mixed => $item instanceof \JsonSerializable ? $item->jsonSerialize() : $item,
            $this->items
        );
    }
}
