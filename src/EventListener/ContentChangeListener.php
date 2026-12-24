<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\EventListener;

use Bolt\Entity\Content;
use Bolt\Entity\Field;
use Bolt\Entity\FieldTranslation;
use Bolt\Entity\Media;
use Bolt\Entity\Relation;
use Bolt\Entity\Taxonomy;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Tomvondracek\Sitemap\Event\SitemapUrlsEvent;
use Tomvondracek\Sitemap\SitemapCache;

/**
 * Drops the cached sitemaps that a flush has changed content of: records, their
 * field values and translations, or taxonomies. Doctrine events catch every way
 * content changes (the editor, status changes, bulk actions, the API), not only
 * those Bolt dispatches events for.
 *
 * With a listener for {@see SitemapUrlsEvent}, which can add URLs that depend on any
 * content, every change drops all sitemaps, also one of a relation or an upload.
 *
 * Not caught: Bolt's timed (de)publishing, a plain SQL update. That shows up when
 * the entry expires, after `max_age` at most.
 *
 * Registered by its attributes, so it works without the copy of config/services.yaml in the project.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ContentChangeListener
{
    /** @var array<string, true>|null slugs of the changed ContentTypes; null = nothing has changed */
    private ?array $contentTypes = null;

    private bool $everything = false;

    public function __construct(
        private readonly SitemapCache $cache,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        $entities = [
            ...$unitOfWork->getScheduledEntityInsertions(),
            ...$unitOfWork->getScheduledEntityUpdates(),
            ...$unitOfWork->getScheduledEntityDeletions(),
            ...array_map(static fn (PersistentCollection $collection): ?object => $collection->getOwner(), [
                ...$unitOfWork->getScheduledCollectionUpdates(),
                ...$unitOfWork->getScheduledCollectionDeletions(),
            ]),
        ];

        $hasListeners = $this->eventDispatcher->hasListeners(SitemapUrlsEvent::class);
        foreach ($entities as $entity) {
            if ($hasListeners && ($entity instanceof Relation || $entity instanceof Media)) {
                $this->everything = true;
            } elseif ($entity instanceof Taxonomy) {
                $this->contentTypes ??= [];
            } elseif ($entity instanceof Content || $entity instanceof Field || $entity instanceof FieldTranslation) {
                $contentType = $this->contentTypeOf($entity);
                $this->everything = $this->everything || $contentType === null;
                $this->contentTypes[(string) $contentType] = true;
            }
        }

        $this->everything = $this->everything || ($hasListeners && $this->contentTypes !== null);
    }

    /**
     * Only once the changes are in the database, so a request that renders right
     * after the invalidation reads the new content.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->everything) {
            $this->cache->invalidate();
        } elseif ($this->contentTypes !== null) {
            $this->cache->invalidate(array_map(strval(...), array_keys($this->contentTypes)));
        }

        $this->everything = false;
        $this->contentTypes = null;
    }

    /**
     * The slug of the ContentType, or null when a field does not know its record.
     */
    private function contentTypeOf(Content|Field|FieldTranslation $entity): ?string
    {
        if ($entity instanceof FieldTranslation) {
            $entity = $entity->getTranslatable();
        }

        if ($entity instanceof Field) {
            $entity = $entity->getContent();
        }

        return $entity instanceof Content ? $entity->getContentType() : null;
    }
}
