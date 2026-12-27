<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Content;

use Bolt\Entity\Content;
use DateTimeImmutable;

/**
 * The published content a sitemap lists. Abstracted from Doctrine so the
 * sitemap logic can be tested without a database.
 */
interface ContentSource
{
    /**
     * Ids of the published records of a ContentType, ascending.
     *
     * @return list<int>
     */
    public function publishedIds(string $contentType): array;

    /**
     * The records with these ids, with their fields loaded, in the given order. A record is only
     * for reading, and only until the next one is asked for.
     *
     * @param list<int> $ids
     * @param list<string> $fields names of the fields that the caller reads; a set or a collection
     *                             with everything inside it; [] = all fields
     *
     * @return iterable<Content>
     */
    public function byIds(array $ids, array $fields = []): iterable;

    /**
     * The latest modification of a published record of a ContentType.
     */
    public function lastModified(string $contentType): ?DateTimeImmutable;

    /**
     * The published record a `homepage: <contenttype>/<id or slug>` setting points
     * to; without an id or slug, the first published record.
     */
    public function findPublishedId(string $contentType, ?string $idOrSlug): ?int;

    /**
     * The distinct slugs of a taxonomy's terms that a published record has, sorted.
     *
     * @return list<string>
     */
    public function taxonomySlugs(string $type): array;
}
