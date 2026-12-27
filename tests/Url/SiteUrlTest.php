<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Tests\Url;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Tomvondracek\Sitemap\Tests\Fixtures\Fixtures;
use Tomvondracek\Sitemap\Tests\Fixtures\Harness;

final class SiteUrlTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        Request::setTrustedProxies([], 0);
    }

    public function testOriginIsTheCanonicalHost(): void
    {
        $siteUrl = Fixtures::siteUrl('https://www.example.com/blog/');

        self::assertSame('https://www.example.com', $siteUrl->origin());
        self::assertSame('https://www.example.com/blog/o-n%C3%A1s', $siteUrl->absolute('/blog/o-nás'));
        self::assertSame('https://cdn.example.net/a%20b.jpg', $siteUrl->absolute('https://cdn.example.net/a b.jpg'), 'absolute URLs keep their host');
    }

    public function testOriginWithPortAndIdnHost(): void
    {
        self::assertSame('https://xn--hky-ela4t.cz:8443', Fixtures::siteUrl('https://háčky.cz:8443/')->origin());
    }

    public function testRequestHostWithoutCanonical(): void
    {
        self::assertSame('http://internal.example.org', Fixtures::siteUrl('/')->origin());
    }

    public function testNoOriginOutsideARequest(): void
    {
        self::assertNull(Fixtures::siteUrl(null)->origin());
    }

    public function testSiteLocales(): void
    {
        $locales = Fixtures::siteLocales('cs');

        self::assertSame('cs', $locales->default());
        self::assertSame(['cs'], $locales->forContentType(null));
        self::assertSame(['en', 'cs'], $locales->forContentType(Fixtures::contentType('pages', [
            'locales' => ['en', ' cs ', 'en', ''],
        ])));
        self::assertSame('cs', $locales->defaultOf(['en', 'cs']));
        self::assertSame('en', $locales->defaultOf(['en', 'de']));
        self::assertSame('en', Fixtures::siteLocales('')->default(), 'a missing %locale% falls back to en');
    }

    /**
     * As an editor can type a canonical URL.
     */
    public function testAUrlWithoutASchemeIsNoPath(): void
    {
        self::assertSame('https://other.example.org/a', Fixtures::siteUrl()->absolute('//other.example.org/a'));
    }

    /**
     * What is compared with other URLs. A made-up host in a request must not decide it.
     *
     * @param list<string> $trusted patterns of `framework.trusted_hosts`
     */
    #[DataProvider('ownUrls')]
    public function testPath(?string $canonical, array $trusted, string $url, string $path): void
    {
        $harness = new Harness([], general: [
            'canonical' => $canonical,
        ]);
        $harness->visit('http://example.com/sitemap.xml');
        Request::setTrustedHosts($trusted);

        self::assertSame($path, $harness->siteUrl->path($url));
    }

    /**
     * @return iterable<string, array{string|null, list<string>, string, string}>
     */
    public static function ownUrls(): iterable
    {
        yield 'a path' => ['https://example.com', [], '/a', '/a'];
        yield 'the canonical host' => ['https://example.com', [], 'https://example.com/a?b=c', '/a?b=c'];
        yield 'the homepage' => ['https://example.com', [], 'https://example.com', ''];
        yield 'another scheme' => ['https://example.com', [], 'http://example.com/a', 'http://example.com/a'];
        yield 'another port' => ['https://example.com', [], 'https://example.com:1/a', 'https://example.com:1/a'];
        yield 'another site' => ['https://example.com', [], 'https://other.org/a', 'https://other.org/a'];
        yield 'any scheme of a canonical host without one' => ['example.com', [], 'https://example.com/a', '/a'];
        yield 'another site, scheme not known' => ['example.com', [], 'https://other.org/a', 'https://other.org/a'];
        yield 'nothing known' => [null, [], 'https://any.org/a', '/a'];
        yield 'a trusted host' => [null, ['^(www\.)?example\.com$'], 'https://www.example.com:8443/a', '/a'];
        yield 'a host that is not trusted' => [null, ['^(www\.)?example\.com$'], 'https://other.org/a', 'https://other.org/a'];
    }

    #[TestWith(['/sitemap.xml', '/index.php', ''])]
    #[TestWith(['/index.php/sitemap.xml', '/index.php', '/index.php'])]
    #[TestWith(['/index%2Ephp/sitemap.xml', '/index.php', '/index.php'])]
    #[TestWith(['/my%20site/sitemap.xml', '/my site/index.php', '/my%20site'])]
    #[TestWith(['/my%20s%69te/sitemap.xml', '/my site/index.php', '/my%20site'])]
    #[TestWith(['/m%c5%afj/sitemap.xml', "/m\u{16F}j/index.php", '/m%C5%AFj'])]
    #[TestWith(['/100%25/sitemap.xml', '/100%/index.php', '/100%25'])]
    #[TestWith(['/x/sub/index.php/sitemap.xml', '/sub/index.php', '/sub/index.php'])]
    public function testBaseUrlHasOneSpelling(string $path, string $script, string $baseUrl): void
    {
        $harness = new Harness([]);
        $harness->visit('https://example.com' . $path, $script);

        self::assertSame($baseUrl, $harness->siteUrl->baseUrl());
    }

    /**
     * Only a proxy that Symfony trusts can put something in front of it.
     */
    public function testBaseUrlBehindAProxy(): void
    {
        $harness = new Harness([]);
        $baseUrls = [];
        foreach ([0, Request::HEADER_X_FORWARDED_PREFIX] as $trusted) {
            Request::setTrustedProxies(['127.0.0.1'], $trusted);
            foreach (['/sitemap.xml', '/x/sub/index.php/sitemap.xml'] as $path) {
                $harness->visit('https://example.com' . $path, '/sub/index.php')
                    ->headers->set('X-Forwarded-Prefix', '/blog/');
                $baseUrls[] = $harness->siteUrl->baseUrl();
            }
        }

        self::assertSame(['', '/sub/index.php', '/blog', '/blog/sub/index.php'], $baseUrls);
    }

    public function testBaseUrlOutsideARequest(): void
    {
        self::assertSame('', Fixtures::siteUrl(null)->baseUrl());
    }
}
