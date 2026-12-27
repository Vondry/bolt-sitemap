<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap;

use Tomvondracek\Sitemap\Tests\Fixtures\CountedTrim;

/**
 * Called in place of PHP's own function from this namespace, and only counts.
 */
function mb_rtrim(string $string, ?string $characters = null): string
{
    CountedTrim::$bytes += mb_strlen($string, '8bit');

    return \mb_rtrim($string, $characters);
}
