<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Content;

use Bolt\Configuration\Content\ContentType;
use Bolt\Entity\Content;
use Bolt\Entity\Field;
use Bolt\Entity\Field\ImageField;
use Bolt\Entity\ListFieldInterface;
use Illuminate\Support\Collection;
use Tomvondracek\Sitemap\SitemapConfig;
use Tomvondracek\Sitemap\Url\SiteUrl;

/**
 * The images of a record for `<image:image>`: by default its first
 * image, the one Bolt's `|image` filter returns; with `images.fields` configured
 * for its ContentType, every image in those image and imagelist fields.
 */
final readonly class Images
{
    /**
     * Most `<image:image>` entries one `<url>` may have.
     */
    public const MAX_PER_URL = 1000;

    /**
     * Bolt's field types that are no image and have none inside. Any other type may be one: the
     * class of an extension's field can extend Bolt's.
     */
    private const TYPES_WITHOUT_IMAGES = [
        'article', 'checkbox', 'data', 'date', 'email', 'embed', 'file', 'filelist', 'hidden', 'html', 'markdown',
        'number', 'redactor', 'select', 'seo', 'slug', 'templateselect', 'text', 'textarea',
    ];

    public function __construct(
        private SiteUrl $siteUrl,
    ) {
    }

    /**
     * The names of the fields that {@see of()} reads; null when it looks inside a
     * set or a collection.
     *
     * @return list<string>|null
     */
    public function fieldNames(ContentType $contentType, SitemapConfig $config): ?array
    {
        if (! $config->images) {
            return [];
        }

        $definitions = self::fields($contentType);
        $names = $config->imageFieldsFor($contentType->getSlug()) ?? array_keys($definitions);

        $fields = [];
        foreach ($names as $name) {
            $definition = $definitions[$name] ?? null;
            if ($definition === null || ! self::mayHaveImages($definition)) {
                continue;
            }

            if (self::fields($definition) !== []) {
                return null;
            }

            $fields[] = $name;
        }

        return $fields;
    }

    /**
     * @param Collection<array-key, mixed> $definition
     */
    private static function mayHaveImages(Collection $definition): bool
    {
        $children = self::fields($definition);

        return $children === []
            ? ! in_array($definition->get('type'), self::TYPES_WITHOUT_IMAGES, true)
            : array_any($children, self::mayHaveImages(...));
    }

    /**
     * The definitions of the fields of a ContentType, a set or a collection.
     *
     * @param Collection<array-key, mixed> $definition
     *
     * @return array<string, Collection<array-key, mixed>>
     */
    private static function fields(Collection $definition): array
    {
        $fields = [];
        $children = $definition->get('fields');
        foreach (is_iterable($children) ? $children : [] as $name => $child) {
            if ($child instanceof Collection && is_string($name)) {
                $fields[$name] = $child;
            }
        }

        return $fields;
    }

    /**
     * @param string|null $locale the language of the page; null = the fields' current one
     *
     * @return list<string> absolute image URLs, without duplicates
     */
    public function of(Content $record, SitemapConfig $config, ?string $locale = null): array
    {
        if (! $config->images) {
            return [];
        }

        $names = $config->imageFieldsFor($record->getContentTypeSlug());

        $paths = [];
        if ($names === null) {
            foreach ($record->getFields() as $field) {
                $paths = $this->collect($field, true, $locale);
                if ($paths !== []) {
                    break;
                }
            }
        } else {
            foreach ($names as $name) {
                if ($record->hasField($name)) {
                    $paths = [...$paths, ...$this->collect($record->getField($name), false, $locale)];
                }
            }
        }

        $urls = array_values(array_unique(array_map($this->siteUrl->absolute(...), $paths)));

        return array_slice($urls, 0, self::MAX_PER_URL);
    }

    /**
     * Paths of the images in a field, recursing into imagelists, sets and
     * collections.
     *
     * @return list<string>
     */
    private function collect(Field $field, bool $firstOnly, ?string $locale): array
    {
        $currentLocale = $field->getLocale();
        if ($locale === null || $locale === $currentLocale) {
            return $this->paths($field, $firstOnly, $locale);
        }

        $field->setLocale($locale);
        try {
            return $this->paths($field, $firstOnly, $locale);
        } finally {
            $field->setLocale($currentLocale);
        }
    }

    /**
     * @return list<string>
     */
    private function paths(Field $field, bool $firstOnly, ?string $locale): array
    {
        if ($field instanceof ImageField) {
            $filename = $field->get('filename');
            $path = is_string($filename) && $filename !== '' ? (string) $field : '';

            return $path === '' ? [] : [$path];
        }

        if (! $field instanceof ListFieldInterface) {
            return [];
        }

        $paths = [];
        foreach ($field->getValue() as $subField) {
            if (! $subField instanceof Field) {
                continue;
            }

            $paths = [...$paths, ...$this->collect($subField, $firstOnly, $locale)];
            if ($firstOnly && $paths !== []) {
                return $paths;
            }
        }

        return $paths;
    }
}
