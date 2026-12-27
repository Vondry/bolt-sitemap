<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap;

use Bolt\Configuration\Config;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * Renders the extension's templates, looked up in the theme first, the way Bolt's
 * TwigAwareController::renderTemplate() does. A template of the default name the
 * theme doesn't have falls back to the one shipped with the extension; a template
 * the project names explicitly must exist.
 */
final readonly class TemplateRenderer
{
    public const TWIG_NAMESPACE = 'bolt-sitemap';

    public function __construct(
        private Environment $twig,
        private Config $boltConfig,
    ) {
    }

    /**
     * @param string $template key of `templates`: index, urlset, stylesheet or script
     * @param array<string, mixed> $context
     */
    public function render(SitemapConfig $config, string $template, array $context): string
    {
        $this->addThemePath();

        return $this->twig->resolveTemplate($this->names($config, $template))
            ->render($context);
    }

    /**
     * Whether a template is the extension's own file, not one of the project.
     */
    public function isShipped(SitemapConfig $config, string $template): bool
    {
        $this->addThemePath();

        $loader = $this->twig->getLoader();
        foreach ($this->names($config, $template) as $name) {
            if ($loader->exists($name)) {
                return realpath($loader->getSourceContext($name)->getPath()) === realpath(dirname(__DIR__) . '/templates/' . SitemapConfig::DEFAULT_TEMPLATES[$template]);
            }
        }

        return false;
    }

    /**
     * @return list<string> the first one that exists is used
     */
    private function names(SitemapConfig $config, string $template): array
    {
        $name = $config->templates[$template] ?? SitemapConfig::DEFAULT_TEMPLATES[$template];
        $shipped = SitemapConfig::DEFAULT_TEMPLATES[$template];

        return $name === $shipped ? [$name, '@' . self::TWIG_NAMESPACE . '/' . $shipped] : [$name];
    }

    private function addThemePath(): void
    {
        $themePath = $this->boltConfig->getPath('theme');
        $templateDirectory = $this->boltConfig->get('theme/template_directory');
        if (is_string($templateDirectory) && $templateDirectory !== '') {
            $themePath .= DIRECTORY_SEPARATOR . $templateDirectory;
        }

        if (! is_dir($themePath)) {
            return;
        }

        $loader = $this->twig->getLoader();
        foreach ($loader instanceof ChainLoader ? $loader->getLoaders() : [$loader] as $filesystemLoader) {
            // Once per process: long-running runtimes keep the loader between requests.
            if ($filesystemLoader instanceof FilesystemLoader && ! in_array($themePath, $filesystemLoader->getPaths(), true)) {
                $filesystemLoader->prependPath($themePath);
            }
        }
    }
}
