<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Content;

use Bolt\Controller\Frontend\TemplateController;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Tomvondracek\Sitemap\Url\SiteUrl;

/**
 * Static (template-only) pages: routes handled by Bolt's TemplateController,
 * typically defined in config/routes.yaml, which no ContentType knows about.
 *
 * Every such route that can be generated without parameters is a page. Its other
 * languages come from routes that are no page of their own:
 *  - the `<name>_locale` twin, whose only variable is `{_locale}`;
 *  - any other route with only `{_locale}` that renders the same template, as long
 *    as no second page renders it too;
 *  - for a route with a path per language (`path: { cs: /o-nas, en: /en/about }`)
 *    the routes `<name>.<locale>` that Symfony makes of it.
 *
 * The default locale keeps the unprefixed URL, so it is never listed twice.
 *
 * The `{_locale}` requirement is expected to be a plain `|`-separated list
 * (`cs|en|de`), as produced by `%app_locales%`.
 *
 * Ported from bolt/sitemap-extension#4.
 */
final readonly class StaticRoutes
{
    public const TEMPLATE_CONTROLLER = TemplateController::class . '::template';

    public function __construct(
        private RouterInterface $router,
        private SiteUrl $siteUrl,
        private string $templateController = self::TEMPLATE_CONTROLLER,
    ) {
    }

    /**
     * @param list<string> $exclude route names to leave out
     *
     * @return list<array{name: string, urls: array<string, array{route: string, url: string}>}> the
     *         pages, each with its URL by locale and the name the route has in a request
     */
    public function collect(string $defaultLocale, array $exclude = []): array
    {
        // Without `general/canonical` nobody knows whether a route with a host of its own is on this site.
        $host = $this->siteUrl->isHostConfigured() ? parse_url($this->siteUrl->origin() ?? '', PHP_URL_HOST) : null;
        $routes = array_filter(
            $this->router->getRouteCollection()
                ->all(),
            fn (Route $route): bool => $route->getDefault('_controller') === $this->templateController
                // A sitemap lists only its own host. A host with a variable is handled below.
                && ($route->getHost() === '' || $route->getHost() === $host || str_contains($route->getHost(), '{'))
        );

        $pages = [];
        foreach ($routes as $name => $route) {
            // getVariables() covers path and host variables, so a route with a host
            // placeholder is skipped rather than failing to generate.
            if ($route->compile()->getVariables() !== []) {
                continue;
            }

            [$page, $locale] = $this->localized($route) ?? [$name, $defaultLocale];
            $url = in_array($name, $exclude, true) || in_array($page, $exclude, true) ? null : $this->url($name, []);
            if ($url !== null) {
                $pages[$page][$locale] ??= [
                    'route' => $page,
                    'url' => $url,
                ];
            }
        }

        $collected = [];
        foreach ($pages as $page => $urls) {
            foreach ($this->localeVariants($routes, $page) as $variant => $locales) {
                foreach ($locales as $locale) {
                    $url = isset($urls[$locale]) ? null : $this->url($variant, [
                        '_locale' => $locale,
                    ]);
                    if ($url !== null) {
                        $urls[$locale] = [
                            'route' => $variant,
                            'url' => $url,
                        ];
                    }
                }
            }

            $collected[] = [
                'name' => $page,
                'urls' => $urls,
            ];
        }

        return $collected;
    }

    /**
     * The name and the locale of a route that Symfony made from a path per language.
     *
     * @return array{string, string}|null
     */
    private function localized(Route $route): ?array
    {
        $name = $route->getDefault('_canonical_route');
        $locale = $route->getDefault('_locale');

        return is_string($name) && is_string($locale) ? [$name, $locale] : null;
    }

    /**
     * The `{_locale}`-only routes with the other languages of a page, with the locales each allows.
     *
     * @param array<string, Route> $routes
     *
     * @return array<string, list<string>> route name => locales
     */
    private function localeVariants(array $routes, string $page): array
    {
        $isVariant = static fn (?Route $route): bool => $route?->compile()->getVariables() === ['_locale'];

        $names = [$page . '_locale'];
        if (! $isVariant($routes[$page . '_locale'] ?? null)) {
            $template = ($routes[$page] ?? null)?->getDefault('templateName');
            $sameTemplate = is_string($template)
                ? array_filter($routes, static fn (Route $route): bool => $route->getDefault('templateName') === $template)
                : [];
            $shared = count(array_filter($sameTemplate, static fn (Route $route): bool => $route->compile()->getVariables() === [])) > 1;
            $names = $shared ? [] : array_keys(array_filter($sameTemplate, $isVariant));
        }

        $variants = [];
        foreach ($names as $name) {
            $variants[$name] = array_values(array_filter(
                array_map(trim(...), explode('|', (string) $routes[$name]->getRequirement('_locale'))),
                static fn (string $locale): bool => $locale !== ''
            ));
        }

        return $variants;
    }

    /**
     * The URL, or null when the route can't be generated (a requirement the
     * locale doesn't match, say): one odd route must not take down the sitemap.
     *
     * @param array<string, string> $params
     */
    private function url(string $route, array $params): ?string
    {
        try {
            return $this->siteUrl->ofGenerated($this->router->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_PATH));
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
