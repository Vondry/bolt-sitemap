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
        return $this->get('index', [], $config, $cached, function () use ($config, $cached): array {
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

            return [
                'body' => $this->renderer->render($config, 'index', [
                    'sitemaps' => $sitemaps,
                ] + $this->humanView($config)),
                'lastmod' => null,
                'count' => count($sitemaps),
            ];
        })['body'];
    }

    /**
     * @return array{body: string, lastmod: string|null, count: int}
     */
    public function child(SitemapConfig $config, Segment $segment, int $chunk, bool $cached = true): array
    {
        return $this->get('urlset', [$segment->fileName($chunk)], $config, $cached, function () use ($config, $segment, $chunk): array {
            $urls = $this->segmentUrls->urls($config, $segment, $chunk);

            $hasImages = false;
            $hasAlternates = false;
            $locs = [];
            $lastmod = null;
            foreach ($urls as $url) {
                $hasImages = $hasImages || $url->images !== [];
                $hasAlternates = $hasAlternates || $url->alternates !== [];
                $locs[] = $this->siteUrl->path($url->loc);
                $lastmod = Lastmod::later($lastmod, $url->lastmod);
            }

            sort($locs);
            // A listener can add or remove other URLs for a made-up host, which would look like a change.
            $isUnknown = $urls === [] || (! $this->siteUrl->isHostConfigured() && $this->segmentUrls->hasListeners());
            $setChangedAt = $isUnknown ? null : $this->stateStore->changedAt(
                // Under another base URL the site has other addresses.
                'sitemap-paths:' . mb_ltrim($this->siteUrl->baseUrl() . '/' . $segment->fileName($chunk), '/'),
                // Without the site's own origin, so that a request through another host or scheme
                // is no change.
                hash('xxh128', implode("\n", $locs)),
                $this->clock->now(),
                // The name without a base URL, as version 1.2 stored it.
                'sitemap-paths:' . $segment->fileName($chunk)
            );
            $lastmod = Lastmod::later($lastmod, $setChangedAt);

            $body = $urls === [] ? '' : $this->renderer->render($config, 'urlset', [
                'urls' => $urls,
                'hasImages' => $hasImages,
                'hasAlternates' => $hasAlternates,
            ] + $this->humanView($config));
            $bytes = mb_strlen($this->siteUrl->replaceStandIn($body));
            if ($bytes > $this->maxBytes) {
                $this->logger->warning('Sitemap: {file} has {bytes} bytes. Search engines accept at most {max}: lower `chunk_size` in config/extensions/tomvondracek-sitemap.yaml.', [
                    'file' => sprintf('sitemap-%s.xml', $segment->fileName($chunk)),
                    'bytes' => $bytes,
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
        return $this->cache->get(['segments', $config], $cached ? $config->maxAge : 0, function () use ($config, $cached): array {
            if ($cached && $config->maxAge > 0 && ! $this->siteUrl->isHostConfigured()) {
                $this->logger->warning('Sitemap: the URLs start with {origin}, the host of the request, because `general/canonical` in config/bolt/config.yaml is not set. Set it with its scheme, like `https://example.com`. Until then, sitemaps with a listener or a template of your own are generated for every request.', [
                    'origin' => $this->siteUrl->origin(),
                ]);
            }

            return $this->registry->all($config);
        });
    }

    /**
     * A sitemap from the cache, or a new one.
     *
     * While `general/canonical` is not set, the host is the one of the request, and anyone can send a
     * made-up one. All hosts share one stored copy then, in which a stand-in marks each place that
     * the extension itself has put the origin in. Only the extension's own code and templates ever
     * see it: what a listener or a template of the project makes of a host is not known, so a sitemap
     * that has any is generated for each request.
     *
     * @param 'index'|'urlset' $template
     * @param list<string> $key
     * @param callable(): array{body: string, lastmod: string|null, count: int} $generate
     *
     * @return array{body: string, lastmod: string|null, count: int}
     */
    private function get(string $template, array $key, SitemapConfig $config, bool $cached, callable $generate, ?Segment $segment = null): array
    {
        $origin = $this->siteUrl->origin();
        $baseUrl = $this->siteUrl->baseUrl();
        $isShared = ! $this->siteUrl->isHostConfigured();
        // Outside a request, such as in a console command, the URLs have no host.
        $isStored = $cached && $config->maxAge > 0 && $origin !== null
            && (! $isShared || (! $this->segmentUrls->hasListeners() && $this->renderer->isShipped($config, $template)));

        $key = [$template, ...$key, $this->boltConfig->get('general/canonical'), $isShared ? null : $origin, $baseUrl, $config];
        [$standIn, $sitemap] = $this->cache->get($key, $isStored ? $config->maxAge : 0, function () use ($isShared, $isStored, $baseUrl, $generate): array {
            $standIn = $isShared && $isStored ? SiteUrl::newStandIn() : null;
            $context = $this->urlGenerator->getContext();
            $requested = $context->getBaseUrl();
            $context->setBaseUrl($baseUrl);
            try {
                return [$standIn, $this->siteUrl->withStandIn($standIn, $generate)];
            } finally {
                $context->setBaseUrl($requested);
            }
        }, $segment);

        if ($standIn !== null) {
            $sitemap['body'] = $this->siteUrl->replaceStandIn($sitemap['body'], $standIn);
        }

        return $sitemap;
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
