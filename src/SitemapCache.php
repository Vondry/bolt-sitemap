<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap;

use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Tomvondracek\Sitemap\Segment\Segment;

/**
 * Keeps generated sitemaps in the app cache, so a crawler request doesn't query
 * the database and render again while nothing has changed.
 *
 * An entry lives as long as browsers and crawlers may cache the response
 * (`max_age`), so the server is never staler than a shared cache already may be.
 * {@see EventListener\ContentChangeListener} drops the entries that content can be
 * in as soon as it changes.
 */
final readonly class SitemapCache
{
    /**
     * On every entry.
     */
    public const TAG = 'tomvondracek_sitemap';

    /**
     * Origins (`scheme://host`) whose sitemaps are stored while `general/canonical` is
     * not set: enough for http and https, with and without www. Anyone can send a
     * made-up Host header, and each would add another copy of all sitemaps.
     */
    public const MAX_ORIGINS = 8;

    private const MARKER = 'tomvondracek_sitemap.marker';
    private const ORIGINS = 'tomvondracek_sitemap.origins';

    public function __construct(
        private TagAwareCacheInterface $cache,
    ) {
    }

    /**
     * The cached value for `$key`, or the result of `$generate`, kept for `$ttl`
     * seconds. Concurrent misses generate once (the cache contracts lock).
     *
     * @template T
     *
     * @param array<array-key, mixed> $key everything the value depends on
     * @param callable(): T $generate
     * @param Segment|null $segment the segment the value belongs to; null = all of them
     *
     * @return T
     */
    public function get(array $key, int $ttl, callable $generate, ?Segment $segment = null): mixed
    {
        if ($ttl < 1) {
            return $generate();
        }

        return $this->cache->get(
            'tomvondracek_sitemap.' . hash('xxh128', serialize($key)),
            function (ItemInterface $item, bool &$save) use ($ttl, $generate, $segment): mixed {
                $item->expiresAfter($ttl);
                $item->tag([self::TAG, self::tagOf($segment)]);

                // A tag gets its version when the entry is saved, so a change during the
                // generation would not be noticed: the entry would be outdated but valid.
                $marker = $this->marker();
                $value = $generate();
                $save = $this->marker() === $marker;

                return $value;
            }
        );
    }

    /**
     * The origins whose sitemaps are stored while `general/canonical` is not set.
     *
     * @return list<string>
     */
    public function origins(): array
    {
        return $this->cache->get(self::ORIGINS, static fn (): array => []);
    }

    public function addOrigin(string $origin, int $ttl): void
    {
        $origins = [...$this->origins(), $origin];

        // INF: store it again, although there is a value.
        $this->cache->get(self::ORIGINS, static function (ItemInterface $item) use ($origins, $ttl): array {
            $item->expiresAfter($ttl);

            return $origins;
        }, INF);
    }

    /**
     * Drops what records of these ContentTypes can be in: their own sitemap, the index,
     * the main sitemap (homepage and singletons) and the taxonomies.
     *
     * @param list<string>|null $contentTypes slugs; null = drop everything
     */
    public function invalidate(?array $contentTypes = null): void
    {
        $this->cache->delete(self::MARKER);

        $this->cache->invalidateTags($contentTypes === null ? [self::TAG] : [
            self::tagOf(null),
            self::tagOf(new Segment('', Segment::MAIN)),
            self::tagOf(new Segment('', Segment::TAXONOMY)),
            ...array_map(static fn (string $slug): string => self::tagOf(new Segment($slug, Segment::CONTENT_TYPE, $slug)), $contentTypes),
        ]);
    }

    private function marker(): string
    {
        return $this->cache->get(self::MARKER, static fn (): string => bin2hex(random_bytes(8)));
    }

    private static function tagOf(?Segment $segment): string
    {
        return self::TAG . '.' . match ($segment?->type) {
            null => 'index',
            // Encoded, because a tag may not contain characters like `{` or `:`.
            Segment::CONTENT_TYPE => 'records.' . rawurlencode((string) $segment->key),
            default => $segment->type,
        };
    }
}
