<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Tests\Controller;

use ArrayObject;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;
use Tomvondracek\Sitemap\Controller\SitemapController;
use Tomvondracek\Sitemap\Event\SitemapUrlsEvent;
use Tomvondracek\Sitemap\Tests\Fixtures\Fixtures;
use Tomvondracek\Sitemap\Tests\Fixtures\Harness;
use Tomvondracek\Sitemap\Url\SitemapUrl;

final class SitemapControllerTest extends TestCase
{
    private Harness $harness;
    private TokenStorage $tokenStorage;

    /** @var list<string> */
    private array $granted = [];

    protected function setUp(): void
    {
        $clanky = Fixtures::contentType('clanky', [
            'singular_slug' => 'clanek',
            'locales' => [],
        ]);
        $this->harness = new Harness([$clanky], [
            Fixtures::content(1, $clanky, [
                'cs' => 'prvni',
            ], '2026-10-24 06:30:00'),
            Fixtures::content(2, $clanky, [
                'cs' => 'druhy',
            ], '2026-10-20 06:30:00'),
        ]);
        $this->tokenStorage = new TokenStorage();
    }

    public function testRoutes(): void
    {
        self::assertSame(['/sitemap.xml', SitemapController::ROUTE_INDEX], $this->route('index'));
        self::assertSame(['/sitemap-{name}.xml', SitemapController::ROUTE_CHILD], $this->route('child'));
        self::assertSame(['/sitemap.css', SitemapController::ROUTE_STYLESHEET], $this->route('stylesheet'));
        self::assertSame(['/sitemap-ui.js', SitemapController::ROUTE_SCRIPT], $this->route('script'));
    }

    public function testIndex(): void
    {
        $request = Request::create('/sitemap.xml');
        $response = $this->controller()->index($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/xml; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('<loc>https://example.com/sitemap-clanky.xml</loc>', (string) $response->getContent());
        self::assertTrue($request->attributes->get(SitemapController::REQUEST_ATTRIBUTE));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
    }

    public function testChild(): void
    {
        $response = $this->controller()->child(Request::create('/sitemap-clanky.xml'), 'clanky');

        self::assertStringContainsString('<loc>https://example.com/clanek/prvni</loc>', (string) $response->getContent());
    }

    public function testUnknownChild(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller()->child(Request::create('/sitemap-nope.xml'), 'nope');
    }

    public function testEmptyChildIsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);

        // `/` is not listed while the homepage setting names no ContentType.
        $this->harness = new Harness([], general: [
            'homepage' => 'missing',
        ]);
        $this->controller()->child(Request::create('/sitemap-main.xml'), 'main');
    }

    public function testLoggedInUserGetsAFreshPrivateCopy(): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null), 'main'));
        $controller = $this->controller();
        $controller->child(Request::create('/sitemap-clanky.xml'), 'clanky');

        $this->harness->source->remove(1);
        $this->harness->registry->reset();
        $response = $controller->child(Request::create('/sitemap-clanky.xml'), 'clanky');

        self::assertStringNotContainsString('clanek/prvni', (string) $response->getContent(), 'not from the cache');
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function testAssetsAreNotFoundUnlessEnabled(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller()->stylesheet(Request::create('/sitemap.css'));
    }

    public function testBundledAssets(): void
    {
        file_put_contents($this->harness->projectDir . '/config/extensions/tomvondracek-sitemap.yaml', Yaml::dump([
            'human_view' => [
                'stylesheet' => true,
                'script' => true,
            ],
        ]));

        $css = $this->controller()->stylesheet(Request::create('/sitemap.css'));
        self::assertSame('text/css; charset=UTF-8', $css->headers->get('Content-Type'));
        self::assertStringStartsWith('@namespace sm url(http://www.sitemaps.org/schemas/sitemap/0.9);', (string) $css->getContent());

        $js = $this->controller()->script(Request::create('/sitemap-ui.js'));
        self::assertSame('text/javascript; charset=UTF-8', $js->headers->get('Content-Type'));
        self::assertStringStartsWith('(() => {', (string) $js->getContent());
        self::assertStringContainsString("document.addEventListener('DOMContentLoaded', run);", (string) $js->getContent());
        self::assertStringNotContainsString('innerHTML', (string) $js->getContent());
        self::assertNotNull($js->getEtag());

        self::assertStringContainsString('<?xml-stylesheet type="text/css" href="/sitemap.css"?>', (string) $this->controller()->index(Request::create('/sitemap.xml'))->getContent());
    }

    private function controller(): SitemapController
    {
        return new SitemapController(
            $this->harness->boltConfig,
            $this->harness->configLoader,
            $this->harness->generator(),
            $this->harness->renderer(),
            $this->tokenStorage,
            Fixtures::parameters([
                'kernel.debug' => false,
            ]),
            $this->authorization(),
        );
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function route(string $method): array
    {
        $attributes = (new ReflectionMethod(SitemapController::class, $method))->getAttributes(Route::class);
        self::assertCount(1, $attributes);
        // Not from the attribute's object: its properties are private before Symfony 7.4.
        $arguments = $attributes[0]->getArguments();
        self::assertSame([Request::METHOD_GET, Request::METHOD_HEAD], $arguments['methods'] ?? null);
        self::assertIsString($arguments[0] ?? null);
        self::assertIsString($arguments['name'] ?? null);

        return [$arguments[0], $arguments['name']];
    }

    /**
     * Bolt's own check covers only its frontend zone, which this controller is not in.
     */
    #[TestWith(['index'])]
    #[TestWith(['child'])]
    public function testASiteInMaintenanceModeShowsNoSitemap(string $action): void
    {
        $this->isInMaintenance();

        try {
            $this->open($action);
            self::fail('No exception.');
        } catch (HttpException $exception) {
            self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $exception->getStatusCode());
        }
    }

    #[TestWith(['index'])]
    #[TestWith(['child'])]
    public function testWhoMaySeeTheSiteDuringMaintenanceMaySeeTheSitemap(string $action): void
    {
        $this->isInMaintenance();
        $this->granted = ['maintenance-mode'];

        self::assertSame(Response::HTTP_OK, $this->open($action)->getStatusCode());
    }

    private function authorization(): AuthorizationCheckerInterface
    {
        $checker = self::createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')
            ->willReturnCallback(fn (string $attribute): bool => in_array($attribute, $this->granted, true));

        return $checker;
    }

    private function isInMaintenance(): void
    {
        $clanky = Fixtures::contentType('clanky');
        $this->harness = new Harness([$clanky], [Fixtures::content(1, $clanky, [
            'cs' => 'prvni',
        ])], general: [
            'maintenance_mode' => true,
        ]);
    }

    private function open(string $action): Response
    {
        return $action === 'index'
            ? $this->controller()
                ->index(Request::create('/sitemap.xml'))
            : $this->controller()
                ->child(Request::create('/sitemap-clanky.xml'), 'clanky');
    }

    /**
     * Symfony also answers under the address of the front controller, however it is spelled, and
     * puts it in front of every URL that it generates.
     */
    #[TestWith(['/index.php', '/index.php'])]
    #[TestWith(['/index%2Ephp', '/index.php'])]
    // With a rewrite rule from `/` to the public folder:
    #[TestWith(['/public', '/public/index.php'])]
    #[TestWith(['/public/index.php', '/public/index.php'])]
    #[TestWith(['/x/y/public/index.php', '/public/index.php'])]
    public function testARequestUnderAnotherBaseUrlChangesNothing(string $base, string $script): void
    {
        $this->harness = $this->site([
            'canonical' => 'https://example.com',
        ]);
        $before = $this->answers('https://example.com', $script);
        self::assertStringContainsString('<loc>https://example.com/clanek/prvni</loc>', $before);
        self::assertStringContainsString('href="/sitemap.css"', $before);
        self::assertStringContainsString('src="/sitemap-ui.js"', $before);

        // An hour later, someone else comes first.
        $this->harness->cache->invalidate();
        $this->harness->clock->modify('2026-10-28 12:00:00');
        $this->answers('https://example.com' . $base, $script);
        self::assertSame($before, $this->answers('https://example.com', $script), 'the stored copy');

        $this->harness->cache->invalidate();
        self::assertSame($before, $this->answers('https://example.com', $script), 'nor the dates');
    }

    #[TestWith(['/sub', '/sub/index.php'])]
    // Without URL rewriting:
    #[TestWith(['/index.php', '/index.php'])]
    #[TestWith(['/sub/index.php', '/sub/index.php'])]
    public function testASiteWithABaseUrlHasItInItsUrls(string $base, string $script): void
    {
        $this->harness = $this->site([
            'canonical' => 'https://example.com',
        ], $base);

        $answers = $this->answers('https://example.com' . $base, $script);

        self::assertStringContainsString("<loc>https://example.com{$base}/sitemap-clanky.xml</loc>", $answers);
        self::assertStringContainsString("<loc>https://example.com{$base}/clanek/prvni</loc>", $answers);
        self::assertStringContainsString("href=\"{$base}/sitemap.css\"", $answers);
        self::assertStringContainsString("src=\"{$base}/sitemap-ui.js\"", $answers);

        $this->harness->source->loads = [];
        self::assertSame($answers, $this->answers('https://example.com' . $base, $script));
        self::assertSame([], $this->harness->source->loads, 'the second answer is a stored copy');
    }

    /**
     * Version 1.2 kept the dates of removals without the base URL in the name.
     */
    public function testASiteInASubfolderKeepsItsDates(): void
    {
        $this->harness = $this->site([
            'canonical' => 'https://example.com',
        ], '/sub');
        mkdir($this->harness->projectDir . '/var/data', 0o777, true);
        file_put_contents($this->harness->projectDir . '/var/data/tomvondracek-sitemap.json', json_encode([
            'sitemap-paths:clanky' => [
                'fingerprint' => hash('xxh128', "/sub/clanek/prvni\n/sub/clanky"),
                'changedAt' => '2026-10-26T01:02:03+00:00',
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertStringContainsString('<lastmod>2026-10-26T01:02:03+00:00</lastmod>', $this->answers('https://example.com/sub', '/sub/index.php'));
        self::assertStringNotContainsString('<lastmod>2026-10-26T01:02:03+00:00</lastmod>', $this->answers('https://example.com/sub/index.php', '/sub/index.php'));
    }

    /**
     * Each character of the base URL can be percent-encoded or not, and anything may precede it.
     */
    public function testBaseUrlsDoNotFillTheCache(): void
    {
        $this->harness = $this->site([
            'canonical' => 'https://example.com',
        ]);
        foreach (['', '/public', '/public/index.php'] as $base) {
            $this->answers('https://example.com' . $base, '/public/index.php');
        }
        $stored = count($this->harness->pool->getValues());

        foreach (['/%70ublic', '/p%75blic', '/public/index%2Ephp', '/public/index%2ephp', '/a/public/index.php', '/b/public/index.php'] as $base) {
            $this->answers('https://example.com' . $base, '/public/index.php');
        }

        self::assertCount($stored, $this->harness->pool->getValues());
    }

    /**
     * Without `general/canonical` the host is the one of the request. Its port is not checked by
     * `trusted_hosts` either.
     */
    public function testMadeUpHostsDoNotTakeThePlaceOfTheRealOne(): void
    {
        $this->harness = $this->site();
        $before = $this->answers('https://example.com');
        $stored = count($this->harness->pool->getValues());

        $this->harness->cache->invalidate();
        $this->harness->clock->modify('2026-10-28 12:00:00');
        for ($i = 1; $i <= 20; ++$i) {
            self::assertStringContainsString("<loc>https://example.com:{$i}/clanky</loc>", $this->answers("https://example.com:{$i}"));
            self::assertStringContainsString("<loc>http://host-{$i}.test/clanky</loc>", $this->answers("http://host-{$i}.test"));
        }

        $this->harness->source->loads = [];
        $after = $this->answers('https://example.com');
        self::assertSame([], $this->harness->source->loads, 'a stored copy');
        self::assertSame($before, $after);
        self::assertCount($stored, $this->harness->pool->getValues());
    }

    /**
     * An address that an editor or the project has typed with the site's host.
     */
    #[TestWith([null])]
    // The scheme is the one of the request:
    #[TestWith(['example.com'])]
    public function testAMadeUpHostDoesNotChangeWhatIsListed(?string $canonical): void
    {
        $this->harness = $this->site($canonical === null ? [] : [
            'canonical' => $canonical,
        ]);
        $this->harness->dispatcher->addListener(SitemapUrlsEvent::class, static function (SitemapUrlsEvent $event): void {
            $event->addUrl(new SitemapUrl('https://example.com/cenik'));
        });
        $before = $this->answers('https://example.com');
        self::assertStringContainsString('<loc>https://example.com/clanek/prvni</loc>', $before);
        self::assertStringNotContainsString('<loc>https://example.com/clanek/druhy</loc>', $before, 'its canonical URL is another page');

        $this->harness->cache->invalidate();
        $this->harness->clock->modify('2026-10-28 12:00:00');
        $this->answers($canonical === null ? 'http://host.test:81' : 'http://example.com');
        self::assertSame($before, $this->answers('https://example.com'), 'the stored copy');

        $this->harness->cache->invalidate();
        self::assertSame($before, $this->answers('https://example.com'), 'nor the dates');
    }

    /**
     * Without `general/canonical` a stored sitemap serves every host. Whoever asks first must not be
     * able to have a part of it replaced that is no address of the site, by sending its host.
     */
    #[TestWith(['http://www.sitemaps.org'])]
    #[TestWith(['http://www.google.com'])]
    #[TestWith(['http://www.w3.org'])]
    #[TestWith(['https://cdn.example.net'])]
    #[TestWith(['http://cdn.example.net'])]
    public function testAHostThatOccursInASitemapDoesNotDamageTheStoredCopy(string $host): void
    {
        $this->harness = $this->siteWithForeignUrls();
        $before = $this->answers('https://example.com');
        foreach ([
            'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"',
            'xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"',
            'xmlns:xhtml="http://www.w3.org/1999/xhtml"',
            '<image:loc>https://cdn.example.net/a.jpg</image:loc>',
            '<image:loc>https://cdn.example.net/b.jpg?c&amp;d=http%3A//www.w3.org/</image:loc>',
            'hreflang="en" href="https://example.com/en/clanek/first"',
        ] as $part) {
            self::assertStringContainsString($part, $before);
        }

        $this->harness->cache->invalidate();
        $this->answers($host);
        $this->harness->source->loads = [];

        self::assertSame($before, $this->answers('https://example.com'));
        self::assertSame([], $this->harness->source->loads, 'a stored copy');
    }

    /**
     * The project's own code gets the addresses that the visitor gets, and may add some of another
     * domain. What it does with a made-up host must not be stored for others.
     */
    #[TestWith(['https://other.example.org'])]
    #[TestWith(['http://host.test:81'])]
    public function testAListenerSeesAndAddsRealUrls(string $host): void
    {
        $this->harness = $this->siteWithForeignUrls();
        /** @var ArrayObject<int, string> $seen */
        $seen = new ArrayObject();
        $this->harness->dispatcher->addListener(SitemapUrlsEvent::class, static function (SitemapUrlsEvent $event) use ($seen): void {
            foreach ($event->getUrls() as $url) {
                $seen->append($url->loc);
            }
            // By its full address:
            $event->setUrls(array_values(array_filter($event->getUrls(), static fn (SitemapUrl $url): bool => $url->loc !== 'https://example.com/clanky')));
            $event->addUrl(new SitemapUrl('https://other.example.org/a'));
            // With the host of the request:
            $parts = parse_url($event->getUrls()[0]->loc);
            $event->addUrl(new SitemapUrl(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . '/b'));
        });
        $before = $this->answers('https://example.com');
        self::assertStringContainsString('<loc>https://other.example.org/a</loc>', $before);
        self::assertStringContainsString('<loc>https://example.com/b</loc>', $before);
        self::assertStringNotContainsString('<loc>https://example.com/clanky</loc>', $before);

        $this->harness->cache->invalidate();
        $seen->exchangeArray([]);
        $this->answers($host);
        self::assertGreaterThan(0, count($seen));
        foreach ($seen as $loc) {
            self::assertStringStartsWith($host . '/', $loc);
        }

        self::assertSame($before, $this->answers('https://example.com'));
    }

    #[TestWith(['sitemap-index.xml.twig', '{% for sitemap in sitemaps %}{{ sitemap.loc }} {% endfor %}{{ sitemaps[0].loc == "https://example.com/sitemap-main.xml" ? "ours" : "foreign" }}'])]
    #[TestWith(['sitemap-urlset.xml.twig', '{% for url in urls %}{{ url.loc }} {% endfor %}{{ urls[0].loc starts with "https://example.com/" ? "ours" : "foreign" }}'])]
    public function testATemplateOfTheThemeSeesRealUrls(string $template, string $source): void
    {
        $this->harness = $this->siteWithForeignUrls();
        mkdir($this->harness->projectDir . '/public/theme/base-2021', 0o777, true);
        file_put_contents($this->harness->projectDir . '/public/theme/base-2021/' . $template, $source);

        $foreign = $this->answers('http://host.test:81');
        self::assertStringContainsString('http://host.test:81/', $foreign);
        self::assertStringContainsString('foreign', $foreign);

        $own = $this->answers('https://example.com');
        self::assertStringContainsString('https://example.com/', $own);
        self::assertStringContainsString('ours', $own);
        self::assertStringNotContainsString('host.test', $own);
    }

    /**
     * Whether a sitemap is stored or not, whoever asked first, and whatever `max_age` is: each host
     * gets the same as if it were the only one.
     */
    public function testAStoredSitemapIsTheOneThatWouldBeGenerated(): void
    {
        $this->harness = $this->siteWithForeignUrls();
        $hosts = ['https://example.com', 'http://example.com', 'http://host.test:81', 'http://www.w3.org', 'https://cdn.example.net'];
        $stored = array_map(fn (string $host): string => $this->answers($host), $hosts);

        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null), 'main'));
        self::assertSame(array_map(fn (string $host): string => $this->answers($host), $hosts), $stored, 'fresh for a logged-in user');

        $this->tokenStorage->setToken(null);
        $this->harness->cache->invalidate();
        foreach ($hosts as $i => $host) {
            self::assertSame($stored[$i], $this->answers($host));
            $this->harness->cache->invalidate();
        }

        $file = $this->harness->projectDir . '/config/extensions/tomvondracek-sitemap.yaml';
        $config = Yaml::parseFile($file);
        self::assertIsArray($config);
        file_put_contents($file, Yaml::dump($config + [
            'max_age' => 0,
        ]));
        self::assertSame($stored, array_map(fn (string $host): string => $this->answers($host), $hosts), 'with max_age: 0');

        foreach ($this->harness->logger->texts as $text) {
            self::assertMatchesRegularExpression('~start with https?://(example\.com|host\.test:81|www\.w3\.org|cdn\.example\.net), ~', $text);
        }
    }

    /**
     * Alternates, images on another server, one of them without a scheme, and the human view.
     */
    private function siteWithForeignUrls(): Harness
    {
        $clanky = Fixtures::contentType('clanky', [
            'singular_slug' => 'clanek',
        ]);
        $record = Fixtures::content(1, $clanky, [
            'cs' => 'prvni',
            'en' => 'first',
        ], '2026-10-24 06:30:00');
        Fixtures::addImage($record, 'image', 'own.jpg');
        Fixtures::addImagelist($record, 'gallery', ['https://cdn.example.net/a.jpg', '//cdn.example.net/b.jpg?c&d=http%3A//www.w3.org/']);

        $harness = new Harness([$clanky], [$record]);
        file_put_contents($harness->projectDir . '/config/extensions/tomvondracek-sitemap.yaml', Yaml::dump([
            'images' => [
                'fields' => [
                    'clanky' => ['image', 'gallery'],
                ],
            ],
            'human_view' => [
                'stylesheet' => true,
                'script' => true,
            ],
        ]));

        return $harness;
    }

    /**
     * A site with bolt-seo and the human view.
     *
     * @param array<string, mixed> $general
     * @param string $base what the addresses that an editor types start with
     */
    private function site(array $general = [], string $base = ''): Harness
    {
        $clanky = Fixtures::contentType('clanky', [
            'singular_slug' => 'clanek',
            'locales' => [],
        ]);
        $first = Fixtures::content(1, $clanky, [
            'cs' => 'prvni',
        ], '2026-10-24 06:30:00');
        $second = Fixtures::content(2, $clanky, [
            'cs' => 'druhy',
        ], '2026-10-20 06:30:00');
        foreach ([$first, $second] as $record) {
            Fixtures::addSeo($record, [
                'canonical' => "https://example.com{$base}/clanek/prvni",
            ]);
        }

        $harness = new Harness([$clanky], [$first, $second], general: $general, seoConfig: []);
        file_put_contents($harness->projectDir . '/config/extensions/tomvondracek-sitemap.yaml', Yaml::dump([
            'human_view' => [
                'stylesheet' => true,
                'script' => true,
            ],
        ]));

        return $harness;
    }

    /**
     * The index and its child sitemaps, each from a request of its own.
     */
    private function answers(string $baseUrl, string $script = '/index.php'): string
    {
        $answers = (string) $this->controller()
            ->index($this->harness->visit($baseUrl . '/sitemap.xml', $script))
            ->getContent();
        foreach (['main', 'clanky'] as $name) {
            $answers .= $this->controller()
                ->child($this->harness->visit(sprintf('%s/sitemap-%s.xml', $baseUrl, $name), $script), $name)
                ->getContent();
        }

        return $answers;
    }
}
