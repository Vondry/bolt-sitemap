<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Url;

use Bolt\Canonical;
use Bolt\Configuration\Config;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use WeakMap;

/**
 * The site's address as `|link(true)` writes it: the host from `general/canonical`
 * when set, otherwise the request's. Every URL in the sitemap is resolved against
 * it, so one file never mixes hosts.
 */
final class SiteUrl
{
    /** @var WeakMap<Request, string|null> what origin() has found, by request */
    private WeakMap $origins;

    /** What the URLs start with in place of the origin, during {@see withStandIn()}. */
    private ?string $standIn = null;

    /**
     * @param Config|null $boltConfig null = the canonical host is certain
     */
    public function __construct(
        private readonly Canonical $canonical,
        private readonly RequestStack $requestStack,
        private readonly ?Config $boltConfig = null,
    ) {
        $this->origins = new WeakMap();
    }

    /**
     * `scheme://host[:port]` of the homepage, with a Punycode host; null outside a
     * request. Site-relative paths (`/about`) already contain the base path.
     */
    public function origin(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return null;
        }

        // Punycode first: parse_url() mangles non-ASCII hosts.
        $homepage = $this->canonical->get('homepage') ?? $request->getSchemeAndHttpHost();
        $parts = parse_url(UrlNormalizer::normalize($homepage));
        if (! isset($parts['scheme'], $parts['host'])) {
            $parts = parse_url($request->getSchemeAndHttpHost());
        }

        if (! isset($parts['scheme'], $parts['host'])) {
            return $this->origins[$request] = null;
        }

        return $this->origins[$request] = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Resolves URLs against a stand-in for the origin while $generate runs, so that the origin of any
     * request can be put there later; null = against the origin. {@see origin()} stays the real one.
     *
     * @template T
     *
     * @param callable(): T $generate
     *
     * @return T
     */
    public function withStandIn(?string $standIn, callable $generate): mixed
    {
        $previous = $this->standIn;
        $this->standIn = $standIn;
        try {
            return $generate();
        } finally {
            $this->standIn = $previous;
        }
    }

    /**
     * A new stand-in: nobody can guess it, so it is nowhere in a text except where it was put.
     */
    public static function newStandIn(): string
    {
        // A scheme of its own, for a URL that has a host but no scheme (`//cdn.example.com/a.jpg`).
        return 's' . bin2hex(random_bytes(12)) . '://h' . bin2hex(random_bytes(12));
    }

    /**
     * Puts the origin of the current request in place of a stand-in.
     *
     * @param string|null $standIn null = the one of {@see withStandIn()}, if it is running
     */
    public function replaceStandIn(string $text, ?string $standIn = null): string
    {
        $standIn ??= $this->standIn;
        if ($standIn === null) {
            return $text;
        }

        $origin = (string) $this->origin();

        return strtr($text, [
            $standIn => $origin,
            explode('://', $standIn)[0] => explode('://', $origin)[0],
        ]);
    }

    /**
     * Whether `general/canonical` names the site's host. Without it the host is the one of the
     * request, which anyone can make up.
     */
    public function isHostConfigured(): bool
    {
        if (! $this->boltConfig instanceof Config) {
            return true;
        }

        $canonical = $this->boltConfig->get('general/canonical');

        return is_string($canonical) && $canonical !== '';
    }

    /**
     * What Symfony's router starts every path with: the folder of the installation, and `/index.php` on a
     * site without URL rewriting.
     *
     * Symfony takes it from the request, as it is spelled there (`/index%2Ephp`), and with anything
     * that precedes the front controller. Here it is one of three, so that nobody can make up more.
     */
    public function baseUrl(): string
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return '';
        }

        $base = rawurldecode($request->getBaseUrl());
        $script = $request->getScriptName();
        if ($script !== '' && str_ends_with($base, $script)) {
            $base = self::trustedPrefix($request) . $script;
        }

        return UrlNormalizer::normalize(strtr($base, [
            '%' => '%25',
            '?' => '%3F',
            '#' => '%23',
        ]));
    }

    /**
     * A URL without the scheme and host of the site, to compare it with another one; a URL on
     * another site stays as it is.
     *
     * A made-up host in a request must not change what a sitemap lists. Without `general/canonical`
     * each host that `trusted_hosts` allows is therefore the site's, and any host without that.
     */
    public function path(string $url): string
    {
        if (preg_match('~^([a-z][a-z0-9+.\-]*://[^/?#]*)(.*)$~is', $url, $parts) !== 1) {
            return $url;
        }

        return $this->isOwnOrigin($parts[1]) ? $parts[2] : $url;
    }

    private function isOwnOrigin(string $origin): bool
    {
        $own = $this->knownOrigin() ?? '';
        if ($origin === $own) {
            return true;
        }

        if (! $this->isHostConfigured()) {
            $host = (string) parse_url($origin, PHP_URL_HOST);
            $trusted = Request::getTrustedHosts();

            return $trusted === [] || array_any($trusted, static fn (string $pattern): bool => preg_match($pattern, $host) === 1);
        }

        // `canonical: example.com`: the scheme is the one of the request.
        $canonical = $this->boltConfig?->get('general/canonical');

        return is_string($canonical) && ! str_starts_with($canonical, 'http')
            && preg_replace('~^https?:~', '', $origin) === preg_replace('~^https?:~', '', $own);
    }

    /**
     * What URLs are resolved against: the origin of the current request, without asking Bolt again,
     * because that generates a URL each time, or its stand-in.
     */
    private function knownOrigin(): ?string
    {
        if ($this->standIn !== null) {
            return $this->standIn;
        }

        $request = $this->requestStack->getCurrentRequest();

        return $request === null ? null : $this->origins[$request] ?? $this->origin();
    }

    /**
     * The folder that a proxy publishes the site in, when Symfony is told to trust it.
     */
    private static function trustedPrefix(Request $request): string
    {
        if (! $request->isFromTrustedProxy() || (Request::getTrustedHeaderSet() & Request::HEADER_X_FORWARDED_PREFIX) === 0) {
            return '';
        }

        return mb_rtrim(mb_trim(explode(',', (string) $request->headers->get('X-Forwarded-Prefix'))[0]), '/');
    }

    /**
     * The URL of what Symfony's router generated for `ABSOLUTE_PATH`. For a route with a host or a
     * scheme of its own that is no path, but a URL on the request's host.
     */
    public function ofGenerated(string $generated): string
    {
        return $this->absolute((string) preg_replace('~^(?:[a-z][a-z0-9+.\-]*:)?//[^/?#]*~i', '', $generated));
    }

    /**
     * An absolute, normalized URL for a site-relative path; absolute URLs are only
     * normalized, and `//host/path` gets the site's scheme.
     */
    public function absolute(string $pathOrUrl): string
    {
        if (str_starts_with($pathOrUrl, '//')) {
            $scheme = parse_url($this->knownOrigin() ?? '', PHP_URL_SCHEME);
            $pathOrUrl = (is_string($scheme) ? $scheme : 'https') . ':' . $pathOrUrl;
        }

        if (preg_match('~^[a-z][a-z0-9+.\-]*://~i', $pathOrUrl) === 1) {
            return UrlNormalizer::normalize($pathOrUrl);
        }

        return UrlNormalizer::normalize(($this->knownOrigin() ?? '') . '/' . mb_ltrim($pathOrUrl, '/'));
    }
}
