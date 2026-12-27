<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Content;

use Bolt\Configuration\Config;
use Bolt\Configuration\Content\FieldType;
use Bolt\Entity\Content;
use Bolt\Entity\Field;
use Bolt\Entity\Field\CollectionField;
use Bolt\Entity\Field\SetField;
use Bolt\Entity\Taxonomy;
use Bolt\Enum\Statuses;
use Bolt\Repository\ContentRepository;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Illuminate\Support\Collection;

final readonly class DoctrineContentSource implements ContentSource
{
    /**
     * Records loaded per query.
     */
    public const BATCH_SIZE = 100;

    /**
     * The fields that ContentFillListener fills.
     */
    private const PARENTS = SetField::class . ', ' . CollectionField::class;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Config $boltConfig,
    ) {
    }

    public function publishedIds(string $contentType): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->entityManager->createQueryBuilder()
            ->select('c.id')
            ->from(Content::class, 'c')
            ->where('c.contentType = :contentType')
            ->andWhere('c.status = :status')
            ->setParameter('contentType', $contentType)
            ->setParameter('status', Statuses::PUBLISHED)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Loads the records in batches, with their fields and field translations
     * fetch-joined: a plain `findBy()` loads those per record (N+1 queries).
     *
     * With the names of the fields it needs, a caller also avoids Bolt's
     * ContentFillListener, which runs a query for each set and collection it finds. The ones that the
     * caller asks for are filled here.
     *
     * Each record is detached once the caller is done with it. A large sitemap does
     * not keep every record in the identity map, and nothing can save a record that
     * has only some of its fields.
     */
    public function byIds(array $ids, array $fields = []): iterable
    {
        foreach (array_chunk($ids, self::BATCH_SIZE) as $batch) {
            $contents = $this->load($batch, $fields);
            if ($fields !== []) {
                $this->loadNested($contents, $fields);
                // The condition on the fields also drops the records that have none of them.
                $contents += $this->load(array_values(array_diff($batch, array_keys($contents))), []);
            }

            try {
                foreach ($batch as $id) {
                    if (isset($contents[$id])) {
                        yield $contents[$id];

                        $this->detach($contents[$id]);
                        unset($contents[$id]);
                    }
                }
            } finally {
                // The caller stopped halfway.
                foreach ($contents as $content) {
                    $this->detach($content);
                }
            }
        }
    }

    /**
     * @param list<int> $ids
     * @param list<string> $fields
     *
     * @return array<int, Content> by id
     */
    private function load(array $ids, array $fields): array
    {
        if ($ids === []) {
            return [];
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('c', 'f', 't')
            ->from(Content::class, 'c')
            ->leftJoin('c.fields', 'f')
            ->leftJoin('f.translations', 't')
            ->where('c.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('c.id', 'ASC');
        if ($fields !== []) {
            // Not in the join's own condition: Doctrine refuses that for a field, because the
            // field in turn fetches its record eagerly.
            $query->andWhere('f.id IS NULL OR (f.parent IS NULL AND f.name IN (:fields) AND f NOT INSTANCE OF (' . self::PARENTS . '))')
                ->setParameter('fields', $fields);
        }

        /** @var list<Content> $contents */
        $contents = $query->getQuery()
            ->getResult();

        $byId = [];
        foreach ($contents as $content) {
            $byId[(int) $content->getId()] = $content;
        }

        return $byId;
    }

    /**
     * Adds the sets and collections among these fields, with everything inside them, the way Bolt's
     * ContentFillListener fills them, but with one query for each level of nesting.
     *
     * @param array<int, Content> $contents of one ContentType, by id
     * @param list<string> $names
     */
    private function loadNested(array $contents, array $names): void
    {
        $definitions = ($contents === [] ? null : reset($contents)->getDefinition())?->get('fields');
        $names = array_values(array_filter($names, static function (string $name) use ($definitions): bool {
            $definition = $definitions instanceof Collection ? $definitions->get($name) : null;

            return $definition instanceof Collection && $definition->get('fields') instanceof Collection;
        }));
        if ($names === []) {
            return;
        }

        $level = $this->fields('f.content IN (:in) AND f.parent IS NULL AND f.name IN (:names) AND f INSTANCE OF (' . self::PARENTS . ')', array_keys($contents), [
            'names' => $names,
        ]);
        $loaded = [];
        /** @var array<int, list<string>> $paths the names of the fields around a field, from the outside, by its id */
        $paths = [];
        while ($level !== []) {
            $parents = [];
            foreach ($level as $field) {
                $id = (int) $field->getId();
                $parent = $field->getParent();
                $paths[$id] = $parent instanceof Field ? [...$paths[(int) $parent->getId()], $parent->getName()] : [];
                $content = $contents[(int) $field->getContent()?->getId()] ?? null;
                if ($content === null) {
                    continue;
                }

                $this->fill($field, $content, $paths[$id]);
                $loaded[(int) $content->getId()][] = $field;
                if ($field instanceof SetField || $field instanceof CollectionField) {
                    $parents[$id] = $field;
                }
            }

            $level = $parents === [] ? [] : $this->fields('f.parent IN (:in)', array_keys($parents));
            $children = [];
            foreach ($level as $child) {
                $children[(int) $child->getParent()?->getId()][] = $child;
            }
            foreach ($parents as $id => $parent) {
                $defined = $parent->getDefinition()
                    ->get('fields');
                $parent->setValue($parent instanceof SetField ? $children[$id] ?? [] : array_values(array_filter(
                    $children[$id] ?? [],
                    static fn (Field $child): bool => $defined instanceof Collection && $defined->has($child->getName())
                )));
            }
        }

        foreach ($loaded as $id => $fields) {
            $this->add($contents[$id], $fields);
        }
    }

    /**
     * @param list<int> $in ids for the condition
     * @param array<string, mixed> $parameters
     *
     * @return list<Field>
     */
    private function fields(string $condition, array $in, array $parameters = []): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('f', 't')
            ->from(Field::class, 'f')
            ->leftJoin('f.translations', 't')
            ->where($condition)
            ->setParameter('in', $in)
            ->orderBy('f.sortorder', 'ASC')
            ->addOrderBy('f.id', 'ASC');
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        /** @var list<Field> $fields */
        $fields = $query->getQuery()
            ->getResult();

        return $fields;
    }

    /**
     * As ContentFillListener::fillField().
     *
     * @param list<string> $path the names of the fields around it
     */
    private function fill(Field $field, Content $content, array $path): void
    {
        $definition = $content->getDefinition();
        if ($definition !== null) {
            $field->setDefinition($field->getName(), FieldType::factory($field->getName(), $definition, $path));
        }

        // The site's settings, from a field that Bolt has filled.
        $filled = $content->getRawFields()
            ->first();
        if ($filled instanceof Field) {
            $field->setDefaultLocale($filled->getDefaultLocale());
            $field->setUseDefaultLocale($filled->useDefaultLocale());
        }
    }

    /**
     * Adds fields to a record, in their order.
     *
     * @param list<Field> $fields
     */
    private function add(Content $content, array $fields): void
    {
        $collection = $content->getRawFields();
        foreach ($collection as $field) {
            $fields[] = $field;
        }
        usort($fields, static fn (Field $a, Field $b): int => [$a->getSortorder(), $a->getId()] <=> [$b->getSortorder(), $b->getId()]);

        // Behind Doctrine's collection, which would delete the fields that are taken out of it.
        $target = $collection instanceof PersistentCollection ? $collection->unwrap() : $collection;
        $target->clear();
        foreach ($fields as $field) {
            $target->set((int) $field->getId(), $field);
        }
    }

    public function lastModified(string $contentType): ?DateTimeImmutable
    {
        $latest = $this->entityManager->createQueryBuilder()
            ->select('MAX(c.modifiedAt)')
            ->from(Content::class, 'c')
            ->where('c.contentType = :contentType')
            ->andWhere('c.status = :status')
            ->setParameter('contentType', $contentType)
            ->setParameter('status', Statuses::PUBLISHED)
            ->getQuery()
            ->getSingleScalarResult();

        if ($latest instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($latest);
        }

        // MAX() returns the raw database value, a string; Bolt stores dates in UTC
        // (Content::setModifiedAt() converts them).
        return is_string($latest) && $latest !== '' ? new DateTimeImmutable($latest, new DateTimeZone('UTC')) : null;
    }

    public function findPublishedId(string $contentType, ?string $idOrSlug): ?int
    {
        $ids = $this->publishedIds($contentType);

        if ($idOrSlug === null) {
            return $ids[0] ?? null;
        }

        if (ctype_digit($idOrSlug)) {
            return in_array((int) $idOrSlug, $ids, true) ? (int) $idOrSlug : null;
        }

        /** @var ContentRepository $repository */
        $repository = $this->entityManager->getRepository(Content::class);
        $record = $repository->findOneBySlug($idOrSlug, $this->boltConfig->getContentType($contentType));
        $id = $record?->getId();

        return $id !== null && in_array($id, $ids, true) ? $id : null;
    }

    public function taxonomySlugs(string $type): array
    {
        /** @var list<string> $slugs */
        $slugs = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT t.slug')
            ->from(Taxonomy::class, 't')
            // Bolt keeps a term that no record has any more, and one that only drafts have.
            ->innerJoin('t.content', 'c')
            ->where('t.type = :type')
            ->andWhere('c.status = :status')
            ->setParameter('type', $type)
            ->setParameter('status', Statuses::PUBLISHED)
            ->orderBy('t.slug', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_filter($slugs, static fn (mixed $slug): bool => is_string($slug) && $slug !== ''));
    }

    /**
     * Not `clear()`: that would also detach the logged-in user (loaded as an
     * author), which the security token and voters keep using.
     */
    private function detach(Content $content): void
    {
        foreach ($content->getRawFields() as $field) {
            foreach ($field->getTranslations() as $translation) {
                $this->entityManager->detach($translation);
            }
            $this->entityManager->detach($field);
        }

        $this->entityManager->detach($content);
    }
}
