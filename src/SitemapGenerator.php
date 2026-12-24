<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap;

use Bolt\Configuration\Config;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tomvondracek\Sitemap\Controller\SitemapController;
use Tomvondracek\Sitemap\Segment\Segment;
use Tomvondracek\Sitemap\Segment\SegmentRegistry;
use Tomvondracek\Sitemap\Segment\SegmentUrls;
use Tomvondracek\Sitemap\State\StateStore;
use Tomvondracek\Sitemap\Url\Lastmod;
use Tomvondracek\Sitemap\Url\SiteUrl;

/**
 * Generates the sitemap index and its child sitemaps.
 *
 * A child's `<lastmod>` in the index is the later of its newest URL's and the
 * last time a URL was added to or removed from it; a child without
 * either has none. Children without URLs are left out: an empty `<urlset>` is not
 * valid.
 */
final readonly class SitemapGenerator
{
    /**
     * The protocol's limit for an uncompressed file.
     */
    public const MAX_BYTES = 52_428_800;

    public function __construct(
        private SegmentRegistry $registry,
        private SegmentUrls $segmentUrls,
        private TemplateRenderer $renderer,
        private StateStore $stateStore,
        private SitemapCache $cache,
        private SiteUrl $siteUrl,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private Config $boltConfig,
        private LoggerInterface $logger,
        private int $maxBytes = self::MAX_BYTES,
    ) {
    }

    /**
     * @param bool $cached whether a cached copy may be used
     */
    public function index(SitemapConfig $config, bool $cached = true): string
    {
        return $this->cache->get(['index', $this->siteUrl->origin(), $config], $this->ttl($config, $cached), function () use ($config, $cached): string {
            $sitemaps = [];
            foreach ($this->segments($config, $cached) as $segment) {
                for ($chunk = 1; $chunk <= $segment->chunks; ++$chunk) {
                    $child = $this->child($config, $segment, $chunk, $cached);
                    if ($child['count'] > 0) {
                        $sitemaps[] = [
                            'loc' => $this->childUrl($segment->fileName($chunk)),
                            'lastmod' => $child['lastmod'],
                        ];
                    }
                }
            }

            return $this->renderer->render($config, 'index', [
                'sitemaps' => $sitemaps,
            ] + $this->humanView($config));
        });
    }

    /**
     * @return array{body: string, lastmod: string|null, count: int}
     */
    public function child(SitemapConfig $config, Segment $segment, int $chunk, bool $cached = true): array
    {
        $key = ['child', $segment->fileName($chunk), $this->siteUrl->origin(), $config];

        return $this->cache->get($key, $this->ttl($config, $cached), function () use ($config, $segment, $chunk): array {
            $urls = $this->segmentUrls->urls($config, $segment, $chunk);

            $hasImages = false;
            $hasAlternates = false;
            $origin = $this->siteUrl->origin() . '/';
            $locs = [];
            $lastmod = null;
            foreach ($urls as $url) {
                $hasImages = $hasImages || $url->images !== [];
                $hasAlternates = $hasAlternates || $url->alternates !== [];
                $locs[] = str_starts_with($url->loc, $origin) ? mb_substr($url->loc, mb_strlen($origin) - 1) : $url->loc;
                $lastmod = Lastmod::later($lastmod, $url->lastmod);
            }

            sort($locs);
            $setChangedAt = $urls === [] ? null : $this->stateStore->changedAt(
                // Without the site's own origin, so that a request through another host or scheme
                // is no change.
                'sitemap-paths:' . $segment->fileName($chunk),
                hash('xxh128', implode("\n", $locs)),
                $this->clock->now()
            );
            $lastmod = Lastmod::later($lastmod, $setChangedAt);

            $body = $urls === [] ? '' : $this->renderer->render($config, 'urlset', [
                'urls' => $urls,
                'hasImages' => $hasImages,
                'hasAlternates' => $hasAlternates,
            ] + $this->humanView($config));
            if (mb_strlen($body) > $this->maxBytes) {
                $this->logger->warning('Sitemap: {file} has {bytes} bytes. Search engines accept at most {max}: lower `chunk_size` in config/extensions/tomvondracek-sitemap.yaml.', [
                    'file' => sprintf('sitemap-%s.xml', $segment->fileName($chunk)),
                    'bytes' => mb_strlen($body),
                    'max' => $this->maxBytes,
                ]);
            }

            return [
                'body' => $body,
                'lastmod' => Lastmod::w3c($lastmod),
                'count' => count($urls),
            ];
        }, $segment);
    }

    /**
     * The segment and chunk of /sitemap-<name>.xml, or null when there is none.
     *
     * @param bool $cached whether a cached list of the segments may be used
     *
     * @return array{0: Segment, 1: int}|null
     */
    public function resolve(SitemapConfig $config, string $name, bool $cached = true): ?array
    {
        return $this->registry->resolve($config, $name, $this->segments($config, $cached));
    }

    /**
     * Cached too: the list needs the ids of all records, for the number of files.
     *
     * @return list<Segment>
     */
    private function segments(SitemapConfig $config, bool $cached): array
    {
        return $this->cache->get(['segments', $config], $cached ? $config->maxAge : 0, fn (): array => $this->registry->all($config));
    }

    /**
     * How long a sitemap may be kept; 0 = not at all.
     */
    private function ttl(SitemapConfig $config, bool $cached): int
    {
        if (! $cached || $config->maxAge < 1) {
            return 0;
        }

        $canonical = $this->boltConfig->get('general/canonical');
        if (is_string($canonical) && $canonical !== '') {
            return $config->maxAge;
        }

        $origin = (string) $this->siteUrl->origin();
        $origins = $this->cache->origins();
        if (in_array($origin, $origins, true)) {
            return $config->maxAge;
        }

        if (count($origins) >= SitemapCache::MAX_ORIGINS) {
            return 0;
        }

        $this->cache->addOrigin($origin, $config->maxAge);
        $this->logger->warning('Sitemap: the URLs start with {origin}, the host of the request, because `general/canonical` in config/bolt/config.yaml is not set. Set it with its scheme, like `https://example.com`.', [
            'origin' => $origin,
        ]);

        return $config->maxAge;
    }

    /**
     * The `href` of the stylesheet and the `src` of the script for people opening
     * the sitemap in a browser, or null for none.
     *
     * @return array{stylesheet: string|null, script: string|null}
     */
    private function humanView(SitemapConfig $config): array
    {
        return [
            'stylesheet' => $config->stylesheet === true
                ? $this->urlGenerator->generate(SitemapController::ROUTE_STYLESHEET)
                : ($config->stylesheet === false ? null : $config->stylesheet),
            'script' => $config->script === true
                ? $this->urlGenerator->generate(SitemapController::ROUTE_SCRIPT)
                : ($config->script === false ? null : $config->script),
        ];
    }

    private function childUrl(string $name): string
    {
        return $this->siteUrl->absolute($this->urlGenerator->generate(SitemapController::ROUTE_CHILD, [
            'name' => $name,
        ]));
    }
}
