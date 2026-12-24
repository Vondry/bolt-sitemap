<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Tomvondracek\Sitemap\Segment\Segment;
use Tomvondracek\Sitemap\SitemapCache;

final class SitemapCacheTest extends TestCase
{
    private ArrayAdapter $pool;
    private SitemapCache $cache;
    private int $renders = 0;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->cache = new SitemapCache(new TagAwareAdapter($this->pool));
    }

    public function testRendersOncePerKey(): void
    {
        self::assertSame('body 1', $this->cache->get(['a'], 60, $this->render(...)));
        self::assertSame('body 1', $this->cache->get(['a'], 60, $this->render(...)));
        self::assertSame('body 2', $this->cache->get(['b'], 60, $this->render(...)), 'another key, another entry');
        self::assertSame(2, $this->renders);
    }

    public function testEntryExpiresAfterTheTtl(): void
    {
        $this->cache->get(['a'], 600, $this->render(...));

        $expiries = (new ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($this->pool);
        self::assertIsArray($expiries);
        $bodyExpiries = array_filter($expiries, static fn (mixed $expiry): bool => $expiry !== PHP_INT_MAX);
        self::assertCount(1, $bodyExpiries, 'the body expires, the tag versions do not');
        self::assertEqualsWithDelta(microtime(true) + 600, reset($bodyExpiries), 5);
    }

    public function testZeroTtlRendersEveryTime(): void
    {
        $this->cache->get(['a'], 0, $this->render(...));
        $this->cache->get(['a'], 0, $this->render(...));

        self::assertSame(2, $this->renders);
        self::assertSame([], $this->pool->getValues(), 'nothing stored');
    }

    public function testInvalidateDropsAllEntries(): void
    {
        $this->cache->get(['a'], 60, $this->render(...));
        $this->cache->get(['b'], 60, $this->render(...));

        $this->cache->invalidate();

        self::assertSame('body 3', $this->cache->get(['a'], 60, $this->render(...)));
        self::assertSame('body 4', $this->cache->get(['b'], 60, $this->render(...)));
    }

    private function render(): string
    {
        return 'body ' . ++$this->renders;
    }

    /**
     * The change is not in the result, so it must not be kept as if it were.
     */
    public function testAResultThatIsOutdatedWhenItIsReadyIsNotKept(): void
    {
        $served = $this->cache->get(['a'], 60, function (): string {
            // An editor saves while the sitemap is being generated.
            $this->cache->invalidate();

            return 'outdated';
        });

        self::assertSame('outdated', $served);
        self::assertSame('body 1', $this->cache->get(['a'], 60, $this->render(...)));
        self::assertSame('body 1', $this->cache->get(['a'], 60, $this->render(...)), 'and from then on it is');
    }

    public function testInvalidatesWhatDependsOnAContentType(): void
    {
        $main = new Segment('main', Segment::MAIN);
        $pages = new Segment('pages', Segment::CONTENT_TYPE, 'pages');
        $news = new Segment('news', Segment::CONTENT_TYPE, 'news');
        $tags = new Segment('taxonomy-tags', Segment::TAXONOMY, 'tags');
        foreach ([null, $main, $pages, $news, $tags] as $segment) {
            $this->cache->get([$segment?->name], 60, $this->render(...), $segment);
        }

        $this->cache->invalidate(['news']);

        $kept = [];
        foreach ([null, $main, $pages, $news, $tags] as $segment) {
            $before = $this->renders;
            $this->cache->get([$segment?->name], 60, $this->render(...), $segment);
            if ($this->renders === $before) {
                $kept[] = $segment?->name;
            }
        }
        self::assertSame(['pages'], $kept, 'the index, the homepage and the taxonomies can show any record');
    }
}
