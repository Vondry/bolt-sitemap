<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Tests\Fixtures;

/**
 * How much text the extension passes to mb_rtrim(), once mb_rtrim.php is loaded.
 */
final class CountedTrim
{
    public static int $bytes = 0;
}
