<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Tests\Content;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Tomvondracek\Sitemap\Content\StaticRoutes;
use Tomvondracek\Sitemap\Tests\Fixtures\Fixtures;

/**
 * Ported from bolt/sitemap-extension#4 (StaticRouteCollectorTest).
 */
final class StaticRoutesTest extends TestCase
{
    public function testCollectsATemplateRouteOnTheCanonicalHost(): void
    {
        $routes = new RouteCollection();
        $routes->add('about', Fixtures::templateRoute('/o-nas', 'pages/about.twig'));

        self::assertSame([[
            'name' => 'about',
            'urls' => [
                'cs' => [
                    'route' => 'about',
                    'url' => 'https://example.com/o-nas',
                ],
            ],
        ]], $this->collect($routes));
    }

    public function testSkipsRoutesWithADifferentController(): void
    {
        $routes = new RouteCollection();
        $routes->add('blog', new Route('/blog', [
            '_controller' => 'App\Controller\BlogController::index',
        ]));
        // Legacy redirects (akvelmez: /gdpr → /zasady-ochrany-osobnich-udaju).
        $routes->add('gdpr', new Route('/gdpr', [
            '_controller' => RedirectController::class,
            'path' => '/zasady-ochrany-osobnich-udaju',
        ]));

        self::assertSame([], $this->collect($routes));
    }

    public function testSkipsRoutesThatRequireParameters(): void
    {
        $routes = new RouteCollection();
        $routes->add('article', Fixtures::templateRoute('/article/{slug}', 'pages/article.twig'));

        self::assertSame([], $this->collect($routes));
    }

    /**
     * A host placeholder is not a path variable, so it must still be skipped:
     * generating the URL without the host argument would throw and take down the
     * whole sitemap.
     */
    public function testSkipsRoutesWithAHostVariableWithoutThrowing(): void
    {
        $routes = new RouteCollection();
        $hostRoute = Fixtures::templateRoute('/landing', 'pages/landing.twig');
        $hostRoute->setHost('{sub}.example.com');
        $routes->add('landing', $hostRoute);
        $routes->add('about', Fixtures::templateRoute('/about', 'pages/about.twig'));

        self::assertSame(['about'], array_column($this->collect($routes), 'name'));
    }

    /**
     * Without `general/canonical` only a request knows a host, and that one can be made up.
     */
    public function testARouteWithAHostNeedsTheCanonicalHost(): void
    {
        $routes = new RouteCollection();
        $landing = Fixtures::templateRoute('/landing', 'pages/landing.twig');
        $landing->setHost('example.com');
        $routes->add('landing', $landing);
        $routes->add('about', Fixtures::templateRoute('/about', 'pages/about.twig'));

        $names = [];
        foreach ([[], ['canonical' => 'example.com']] as $general) {
            $siteUrl = Fixtures::siteUrl(config: Fixtures::boltConfig([], $general));
            $names[] = array_column((new StaticRoutes(Fixtures::router($routes), $siteUrl))->collect('cs'), 'name');
        }

        self::assertSame([['about'], ['landing', 'about']], $names);
    }

    public function testExcludesRoutesListedByName(): void
    {
        $routes = new RouteCollection();
        $routes->add('about', Fixtures::templateRoute('/about', 'pages/about.twig'));
        $routes->add('contact', Fixtures::templateRoute('/contact', 'pages/contact.twig'));

        self::assertSame(['about'], array_column($this->collect($routes, ['contact']), 'name'));
    }

    /**
     * eurodeck: `eurodeck_okna_a_dvere` + `eurodeck_okna_a_dvere_locale` with
     * `_locale: '%app_locales%'`; the default locale keeps the unprefixed URL.
     */
    public function testLocaleVariantsProvideTheOtherLanguages(): void
    {
        $routes = new RouteCollection();
        $routes->add('okna', Fixtures::templateRoute('/okna-a-dvere', 'pages-static/okna-a-dvere.twig'));
        $routes->add('okna_locale', Fixtures::templateRoute('/{_locale}/okna-a-dvere', 'pages-static/okna-a-dvere.twig', [
            '_locale' => 'cs|en|de',
        ]));

        self::assertSame([[
            'name' => 'okna',
            'urls' => [
                'cs' => [
                    'route' => 'okna',
                    'url' => 'https://example.com/okna-a-dvere',
                ],
                'en' => [
                    'route' => 'okna_locale',
                    'url' => 'https://example.com/en/okna-a-dvere',
                ],
                'de' => [
                    'route' => 'okna_locale',
                    'url' => 'https://example.com/de/okna-a-dvere',
                ],
            ],
        ]], $this->collect($routes));
    }

    /**
     * Common setup: the default locale is served unprefixed and the `{_locale}`
     * requirement lists only the others.
     */
    public function testDefaultLocaleIsIncludedWhenTheRequirementOmitsIt(): void
    {
        $routes = new RouteCollection();
        $routes->add('about', Fixtures::templateRoute('/about', 'pages/about.twig'));
        $routes->add('about_locale', Fixtures::templateRoute('/{_locale}/about', 'pages/about.twig', [
            '_locale' => 'de|fr',
        ]));

        self::assertSame(['cs', 'de', 'fr'], array_keys($this->collect($routes)[0]['urls']));
    }

    public function testLocaleThatCantBeGeneratedIsSkipped(): void
    {
        $routes = new RouteCollection();
        $routes->add('about', Fixtures::templateRoute('/about', 'pages/about.twig'));
        // Bolt splits %app_locales% without trimming: `cs| en` requires " en".
        $routes->add('about_locale', Fixtures::templateRoute('/{_locale}/about', 'pages/about.twig', [
            '_locale' => 'cs| en',
        ]));

        self::assertSame(['cs'], array_keys($this->collect($routes)[0]['urls']));
    }

    public function testALocaleVariantIsNotAPageOfItsOwn(): void
    {
        $routes = new RouteCollection();
        $routes->add('about_locale', Fixtures::templateRoute('/{_locale}/about', 'pages/about.twig', [
            '_locale' => 'en|de',
        ]));

        self::assertSame([], $this->collect($routes));
    }

    public function testVariantsOfAnotherTemplateDontCount(): void
    {
        $routes = new RouteCollection();
        $routes->add('about', Fixtures::templateRoute('/about', 'pages/about.twig'));
        $routes->add('contact_locale', Fixtures::templateRoute('/{_locale}/contact', 'pages/contact.twig', [
            '_locale' => 'en',
        ]));

        self::assertSame(['cs'], array_keys($this->collect($routes)[0]['urls']));
    }

    public function testRespectsACustomTemplateController(): void
    {
        $routes = new RouteCollection();
        $routes->add('about', new Route('/about', [
            '_controller' => 'App\Controller\CustomController::render',
            'templateName' => 'pages/about.twig',
        ]));

        $staticRoutes = new StaticRoutes(Fixtures::router($routes), Fixtures::siteUrl(), 'App\Controller\CustomController::render');

        self::assertSame(['about'], array_column($staticRoutes->collect('cs'), 'name'));
    }

    /**
     * @param list<string> $exclude
     *
     * @return list<array{name: string, urls: array<string, array{route: string, url: string}>}>
     */
    private function collect(RouteCollection $routes, array $exclude = []): array
    {
        return (new StaticRoutes(Fixtures::router($routes), Fixtures::siteUrl()))->collect('cs', $exclude);
    }

    /**
     * A template can serve several pages, each with its `<name>_locale` twin.
     */
    public function testPagesThatShareATemplateKeepTheirOwnTranslations(): void
    {
        $routes = new RouteCollection();
        foreach ([
            'about' => ['/o-nas', '/o-nas-en'],
            'team' => ['/tym', '/team'],
        ] as $name => [$path, $localized]) {
            $routes->add($name, Fixtures::templateRoute($path, 'pages/static.twig'));
            $routes->add($name . '_locale', Fixtures::templateRoute('/{_locale}' . $localized, 'pages/static.twig', [
                '_locale' => 'cs|en',
            ]));
        }

        self::assertSame([
            'about' => [
                'cs' => 'https://example.com/o-nas',
                'en' => 'https://example.com/en/o-nas-en',
            ],
            'team' => [
                'cs' => 'https://example.com/tym',
                'en' => 'https://example.com/en/team',
            ],
        ], $this->urlsByPage($routes));
    }

    /**
     * With other route names, a template that only one page uses still tells which routes are its
     * translations.
     */
    public function testVariantsWithOtherNamesAreFoundByAnUnsharedTemplate(): void
    {
        $locale = static fn (string $locale): array => [
            '_locale' => $locale,
        ];
        $routes = new RouteCollection();
        $routes->add('about', Fixtures::templateRoute('/o-nas', 'pages/about.twig'));
        $routes->add('about_in_english', Fixtures::templateRoute('/{_locale}/about-us', 'pages/about.twig', $locale('en')));
        $routes->add('about_in_german', Fixtures::templateRoute('/{_locale}/ueber-uns', 'pages/about.twig', $locale('de')));
        // Two pages, so nothing says whose translation `other` is.
        $routes->add('one', Fixtures::templateRoute('/jedna', 'pages/shared.twig'));
        $routes->add('two', Fixtures::templateRoute('/dva', 'pages/shared.twig'));
        $routes->add('other', Fixtures::templateRoute('/{_locale}/other', 'pages/shared.twig', $locale('en')));

        self::assertSame([
            'about' => [
                'cs' => 'https://example.com/o-nas',
                'en' => 'https://example.com/en/about-us',
                'de' => 'https://example.com/de/ueber-uns',
            ],
            'one' => [
                'cs' => 'https://example.com/jedna',
            ],
            'two' => [
                'cs' => 'https://example.com/dva',
            ],
        ], $this->urlsByPage($routes));
    }

    /**
     * `path: { cs: /o-nas, en: /en/about-us }` becomes the routes `about.cs` and `about.en`.
     */
    public function testARouteWithAPathPerLanguageIsOnePage(): void
    {
        $page = $this->collect($this->localizedRoutes())[0];

        self::assertCount(1, $this->collect($this->localizedRoutes()));
        self::assertSame('about', $page['name']);
        // bolt-seo sees the request's route, which is the name without the language.
        self::assertSame([
            'cs' => [
                'route' => 'about',
                'url' => 'https://example.com/o-nas',
            ],
            'en' => [
                'route' => 'about',
                'url' => 'https://example.com/en/about-us',
            ],
        ], $page['urls']);
    }

    public function testARouteWithAPathPerLanguageCanBeExcluded(): void
    {
        self::assertSame([], $this->collect($this->localizedRoutes(), ['about']), 'by its name');
        self::assertSame(['cs'], array_keys($this->collect($this->localizedRoutes(), ['about.en'])[0]['urls']), 'one language of it');
    }

    /**
     * A sitemap lists only its own host.
     */
    public function testARouteOnAnotherHostIsSkipped(): void
    {
        $routes = new RouteCollection();
        $routes->add('landing', Fixtures::templateRoute('/landing', 'pages/landing.twig')->setHost('shop.example.com'));
        $routes->add('here', Fixtures::templateRoute('/here', 'pages/here.twig')->setHost('example.com'));

        self::assertSame([
            'here' => [
                'cs' => 'https://example.com/here',
            ],
        ], $this->urlsByPage($routes));
    }

    /**
     * Symfony answers with a complete URL then, on the host of the request.
     */
    public function testARouteThatRequiresHttpsIsOnTheCanonicalHost(): void
    {
        $routes = new RouteCollection();
        $routes->add('secure', Fixtures::templateRoute('/secure', 'pages/secure.twig')->setSchemes('https'));

        self::assertSame([
            'secure' => [
                'cs' => 'https://example.com/secure',
            ],
        ], $this->urlsByPage($routes));
    }

    /**
     * As Symfony's route loaders write them.
     */
    private function localizedRoutes(): RouteCollection
    {
        $routes = new RouteCollection();
        foreach ([
            'cs' => '/o-nas',
            'en' => '/en/about-us',
        ] as $locale => $path) {
            $route = Fixtures::templateRoute($path, 'pages/about.twig', [
                '_locale' => $locale,
            ]);
            $route->addDefaults([
                '_locale' => $locale,
                '_canonical_route' => 'about',
            ]);
            $routes->add('about.' . $locale, $route);
        }

        return $routes;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function urlsByPage(RouteCollection $routes): array
    {
        $pages = [];
        foreach ($this->collect($routes) as $page) {
            $pages[$page['name']] = array_map(static fn (array $url): string => $url['url'], $page['urls']);
        }

        return $pages;
    }
}
