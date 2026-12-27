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
use Tomvondracek\Sitemap\Tests\Fixtures\Harness;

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
     * The first image can be inside a set or a collection. Only the number of batches may count.
     */
    public function testNumberOfQueriesDoesNotGrowWithImagesInsideSetsAndCollections(): void
    {
        $queries = [];
        foreach ([10, 60] as $records) {
            $harness = $this->galleries($records);
            $harness->urls('galleries');
            $queries[$records] = count($this->database->queries);
        }

        self::assertSame($queries[10], $queries[60]);
    }

    public function testImagesInsideSetsAndCollections(): void
    {
        $harness = $this->galleries(4);

        self::assertSame([
            '/gallery/galerie-1' => ['/files/hero-1.jpg'],
            '/en/gallery/gallery-1' => ['/files/hero-1-en.jpg'],
            '/gallery/galerie-2' => ['/files/photo-2.jpg'],
            '/en/gallery/gallery-2' => ['/files/photo-2.jpg'],
            '/gallery/galerie-3' => ['/files/hero-3.jpg'],
            '/en/gallery/gallery-3' => ['/files/hero-3-en.jpg'],
            '/gallery/galerie-4' => ['/files/photo-4.jpg'],
            '/en/gallery/gallery-4' => ['/files/photo-4.jpg'],
        ], $this->images($harness), 'the first image, in the order of the fields');

        $harness = $this->galleries(2, [
            'images' => [
                'fields' => [
                    'galleries' => ['image', 'blocks', 'hero'],
                ],
            ],
        ]);

        self::assertSame([
            '/gallery/galerie-1' => ['/files/last-1.jpg', '/files/photo-1.jpg', '/files/a-1.jpg', '/files/b-1.jpg', '/files/hero-1.jpg'],
            '/en/gallery/gallery-1' => ['/files/last-1.jpg', '/files/photo-1.jpg', '/files/a-1.jpg', '/files/b-1.jpg', '/files/hero-1-en.jpg'],
            '/gallery/galerie-2' => ['/files/last-2.jpg', '/files/photo-2.jpg', '/files/a-2.jpg', '/files/b-2.jpg'],
            '/en/gallery/gallery-2' => ['/files/last-2.jpg', '/files/photo-2.jpg', '/files/a-2.jpg', '/files/b-2.jpg'],
        ], $this->images($harness), 'every image, in the order of the settings');
        self::assertSame([], $this->database->entityManager->getUnitOfWork()->getIdentityMap()[Content::class] ?? [], 'nothing can save an incomplete record');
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
     * A sitemap over records with a set, a collection with a set in it, and images in all of them.
     *
     * @param array<string, mixed> $config the extension's config
     */
    private function galleries(int $records, array $config = []): Harness
    {
        $image = [
            'type' => 'image',
            'localize' => false,
        ];
        $galleries = Fixtures::contentType('galleries', [
            'singular_slug' => 'gallery',
            'fields' => [
                'slug' => [
                    'type' => 'slug',
                    'localize' => true,
                ],
                'hero' => [
                    'type' => 'set',
                    'localize' => false,
                    'fields' => [
                        'picture' => [
                            'type' => 'image',
                            'localize' => true,
                        ],
                    ],
                ],
                'blocks' => [
                    'type' => 'collection',
                    'localize' => false,
                    'fields' => [
                        'photo' => [
                            'type' => 'set',
                            'localize' => false,
                            'fields' => [
                                'image' => $image,
                            ],
                        ],
                        'album' => [
                            'type' => 'imagelist',
                            'localize' => false,
                        ],
                    ],
                ],
                'image' => $image,
            ],
        ]);
        $this->boltConfig = Fixtures::boltConfig([$galleries], [
            'localization' => [
                'fallback_when_missing' => true,
            ],
        ]);
        $this->database = new Database($this->boltConfig, self::createStub(ManagerRegistry::class));

        for ($id = 1; $id <= $records; ++$id) {
            $this->database->record($id, 'galleries');
            $this->database->field($id, 'slug', 'slug', [
                'cs' => ["galerie-{$id}"],
                'en' => ["gallery-{$id}"],
            ]);
            $hero = $this->database->field($id, 'set', 'hero', [
                'cs' => [],
            ]);
            // Every second one is empty.
            $this->database->field($id, 'image', 'picture', $id % 2 === 1 ? [
                'cs' => $this->file("hero-{$id}.jpg"),
                'en' => $this->file("hero-{$id}-en.jpg"),
            ] : [
                'cs' => $this->file(''),
            ], $hero);
            $blocks = $this->database->field($id, 'collection', 'blocks', [
                'cs' => [],
            ]);
            $photo = $this->database->field($id, 'set', 'photo', [
                'cs' => [],
            ], $blocks);
            $this->database->field($id, 'image', 'image', [
                'cs' => $this->file("photo-{$id}.jpg"),
            ], $photo);
            $this->database->field($id, 'imagelist', 'album', [
                'cs' => [$this->file("a-{$id}.jpg"), $this->file("b-{$id}.jpg")],
            ], $blocks);
            // Not in the definition any more.
            $this->database->field($id, 'image', 'removed', [
                'cs' => $this->file('removed.jpg'),
            ], $blocks);
            $this->database->field($id, 'image', 'image', [
                'cs' => $this->file("last-{$id}.jpg"),
            ]);
        }
        $this->database->queries = [];

        return new Harness([$galleries], config: [
            'listings' => false,
        ] + $config, database: $this->source());
    }

    /**
     * @return array{filename: string}
     */
    private function file(string $name): array
    {
        return [
            'filename' => $name,
        ];
    }

    /**
     * @return array<string, list<string>> the images of each page
     */
    private function images(Harness $harness): array
    {
        $images = [];
        foreach ($harness->urls('galleries') as $url) {
            $images[str_replace(Fixtures::ORIGIN, '', $url->loc)] = str_replace(Fixtures::ORIGIN, '', $url->images);
        }

        return $images;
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
