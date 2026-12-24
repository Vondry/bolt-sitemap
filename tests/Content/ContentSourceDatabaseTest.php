<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Tests\Content;

use Bolt\Configuration\Config;
use Bolt\Configuration\Content\ContentType;
use Bolt\Entity\Content;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Tomvondracek\Sitemap\Content\DoctrineContentSource;
use Tomvondracek\Sitemap\Content\Images;
use Tomvondracek\Sitemap\SitemapConfig;
use Tomvondracek\Sitemap\Tests\Fixtures\Database;
use Tomvondracek\Sitemap\Tests\Fixtures\Fixtures;

/**
 * The queries, run on real tables with Bolt's own entities and listeners.
 */
final class ContentSourceDatabaseTest extends TestCase
{
    private ContentType $pages;
    private Config $boltConfig;
    private Database $database;

    protected function setUp(): void
    {
        $text = [
            'type' => 'text',
            'localize' => false,
        ];
        $this->pages = Fixtures::contentType('pages', [
            'fields' => [
                'title' => [
                    'type' => 'text',
                    'localize' => true,
                ],
                'slug' => [
                    'type' => 'slug',
                    'localize' => true,
                ],
                'body' => [
                    'type' => 'html',
                    'localize' => true,
                ],
                'image' => [
                    'type' => 'image',
                    'localize' => false,
                ],
                'hero' => [
                    'type' => 'set',
                    'localize' => false,
                    'fields' => [
                        'headline' => $text,
                    ],
                ],
                'blocks' => [
                    'type' => 'collection',
                    'localize' => false,
                    'fields' => [
                        'text' => $text,
                    ],
                ],
            ],
        ]);
        $this->boltConfig = Fixtures::boltConfig([$this->pages, Fixtures::contentType('articles')], [
            'localization' => [
                'fallback_when_missing' => true,
            ],
        ]);
        $this->database = new Database($this->boltConfig, self::createStub(ManagerRegistry::class));
    }

    public function testPublishedIds(): void
    {
        $this->database->record(2, 'pages');
        $this->database->record(1, 'pages');
        $this->database->record(3, 'pages', 'draft');
        $this->database->record(4, 'pages', 'held');
        $this->database->record(5, 'articles');

        self::assertSame([1, 2], $this->source()->publishedIds('pages'));
        self::assertSame([], $this->source()->publishedIds('missing'));
    }

    public function testLastModifiedIsOfAPublishedRecordInUtc(): void
    {
        $this->database->record(1, 'pages', modifiedAt: '2026-02-01 10:00:00');
        $this->database->record(2, 'pages', modifiedAt: '2026-03-01 10:00:00');
        $this->database->record(3, 'pages', 'draft', '2026-04-01 10:00:00');

        self::assertSame('2026-03-01T10:00:00+00:00', $this->source()->lastModified('pages')?->format(DATE_ATOM));
        self::assertNull($this->source()->lastModified('articles'));
    }

    /**
     * Bolt keeps the row of a term that nothing uses any more. Its page is empty, and the name of a
     * term that only a draft has is not public yet.
     */
    public function testOnlyTermsOfPublishedRecordsAreListed(): void
    {
        $this->database->record(1, 'pages');
        $this->database->record(2, 'pages');
        $this->database->record(3, 'pages', 'draft');
        $this->database->term('tags', 'windows', [1, 2]);
        $this->database->term('tags', 'doors', [2, 3]);
        $this->database->term('tags', 'secret-product', [3]);
        $this->database->term('tags', 'unused');
        $this->database->term('categories', 'news', [1]);

        self::assertSame(['doors', 'windows'], $this->source()->taxonomySlugs('tags'));
    }

    public function testRecordsHaveWhatASitemapNeeds(): void
    {
        $this->page(1);
        $this->page(2);

        $records = [];
        foreach ($this->source()->byIds([1, 2], $this->fields()) as $record) {
            $records[] = [
                $record->getSlug('cs'),
                $record->getSlug('en'),
                (new Images(Fixtures::siteUrl()))->of($record, SitemapConfig::fromArray([])),
            ];
        }

        self::assertSame([
            ['strana-1', 'page-1', ['https://example.com/files/1.jpg']],
            ['strana-2', 'page-2', ['https://example.com/files/2.jpg']],
        ], $records);
    }

    /**
     * Bolt fills in sets and collections with a query for each. The sitemap reads nothing from the
     * ones here.
     */
    public function testNumberOfQueriesDoesNotGrowWithTheRecords(): void
    {
        for ($id = 1; $id <= 60; ++$id) {
            $this->page($id);
        }

        // The author is loaded once.
        $this->queries([1]);

        self::assertSame(1, $this->queries(range(1, 10)));
        self::assertSame(1, $this->queries(range(11, 60)));
    }

    /**
     * A record without any of the fields that are asked for is still a page.
     */
    public function testRecordsWithoutTheseFieldsAreNotLost(): void
    {
        $this->database->record(1, 'pages');
        $this->page(2);
        $this->database->record(3, 'pages');
        $this->database->field(3, 'text', 'title', [
            'cs' => ['Without a slug'],
        ]);

        $ids = [];
        foreach ($this->source()->byIds([3, 2, 1], ['slug']) as $record) {
            $ids[] = $record->getId();
        }

        self::assertSame([3, 2, 1], $ids);
        self::assertSame([], $this->database->entityManager->getUnitOfWork()->getIdentityMap()[Content::class] ?? [], 'nothing can save an incomplete record');
    }

    /**
     * @param list<int> $ids
     */
    private function queries(array $ids): int
    {
        $this->database->queries = [];
        self::assertCount(count($ids), iterator_to_array($this->source()->byIds($ids, $this->fields()), false));

        return count($this->database->queries);
    }

    private function page(int $id): void
    {
        $this->database->record($id, 'pages');
        $this->database->field($id, 'text', 'title', [
            'cs' => ["Strana {$id}"],
        ]);
        $this->database->field($id, 'slug', 'slug', [
            'cs' => ["strana-{$id}"],
            'en' => ["page-{$id}"],
        ]);
        $this->database->field($id, 'image', 'image', [
            'cs' => [
                'filename' => "{$id}.jpg",
            ],
        ]);
        $hero = $this->database->field($id, 'set', 'hero', [
            'cs' => [],
        ]);
        $this->database->field($id, 'text', 'headline', [
            'cs' => ['Headline'],
        ], $hero);
        $blocks = $this->database->field($id, 'collection', 'blocks', [
            'cs' => [],
        ]);
        $this->database->field($id, 'text', 'text', [
            'cs' => ['Text'],
        ], $blocks);
    }

    /**
     * As SegmentUrls asks for them.
     *
     * @return list<string>
     */
    private function fields(): array
    {
        $images = (new Images(Fixtures::siteUrl()))->fieldNames($this->pages, SitemapConfig::fromArray([]));
        self::assertSame(['image'], $images);

        return ['slug', 'seo', ...$images];
    }

    private function source(): DoctrineContentSource
    {
        return new DoctrineContentSource($this->database->entityManager, $this->boltConfig);
    }
}
