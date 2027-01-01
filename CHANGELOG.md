# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.3.1] - 2027-01-01

### Development

- Temporarily ignored the two `api-platform/core` advisories (`PKSA-y368-ctxy-f5hd`,
  `PKSA-18x2-3py2-6t3d`) already fixed in 4.3.24 (`api-platform/core#9107`) while their metadata
  still lists `<4.4.13`.
- Development dependencies updated: Bolt Core 6.1.11, PHPUnit 12.5.52, ECS 13.4.2 and Rector 2.9.8.

## [1.3.0] - 2026-12-27

### Upgrading

- Set `canonical` in `config/bolt/config.yaml` if you have not yet. Without it, static pages with a
  `host:` of their own are no longer listed, because the host of a request can be made up. For the
  same reason only the path of a canonical URL typed in bolt-seo counts then, unless `trusted_hosts`
  says that its host is another site, and sitemaps with a listener for `SitemapUrlsEvent` or with
  your own XML template are generated for every request instead of being cached.
- If `bin/console cache:clear` fails after the update, delete `var/cache/prod` and run it again: the
  old container still has the old constructors.

### Security

- A request to `/index.php/sitemap.xml`, or to another spelling of it, no longer replaces the stored
  sitemap for everyone with one whose URLs start with `/index.php`, and no longer moves every
  `<lastmod>` to now. Sites in a subfolder and sites without URL rewriting work as before.
- While `canonical` is not set, made-up hosts and ports no longer keep the sitemaps of the real host
  out of the cache, and cost no generation of their own. All hosts share one stored copy, instead of
  one for each of the first eight; only the URLs that the extension generated itself get the host of
  the request. A made-up host no longer moves a `<lastmod>` either.
- A control character in the address of an image on another server no longer makes the whole sitemap
  invalid.

### Performance

- Records with images inside sets and collections no longer cost a query for each of them, which 1.2.0
  had only fixed for ContentTypes without such images: 83 instead of 8,023 queries for 2,000 records
  with a collection of three sets.
- The site's address is worked out once per request instead of for every URL and image.
- A stored sitemap is answered faster: 1 instead of 18 ms for the clean-up of a file with 10,000 URLs
  (PHP 8.5).

## [1.2.1] - 2026-12-26

### Fixed

- On PHP 8.6, the extension caused a deprecation notice because of the name of a class constant.

### Development

- Tested on PHP 8.6 too.
- Development dependencies updated: PHPStan 2.4.1 and ECS 13.3.28.
- The tests use bolt-seo 2.5.

## [1.2.0] - 2026-12-24

### Upgrading

- Set `canonical` in `config/bolt/config.yaml`, with its scheme, if you have not yet. The extension
  now logs a warning when it is missing.
- If `bin/console cache:clear` fails after the update, delete `var/cache/prod` and run it again: the
  old container still has the old constructors.

### Changed

- Taxonomy pages are listed as `/<slug>/<term>` (`/tags/windows`), the canonical URL that Bolt gives
  them, instead of `/tag/windows`.
- A site in maintenance mode answers with 503 for its sitemaps too.
- Only terms that a published record has are listed. Until now, unused terms were in the sitemap,
  and so were the names of terms that only a draft has.
- Records that Bolt shows as error pages (`notfound` and the like) are left out.
- Requires Twig 3.32.1 or newer, which fixes four security vulnerabilities. If your site has an older
  Twig, update with `-W`.

### Fixed

- A request through another host or scheme no longer moves every `<lastmod>` to now. The dates of
  removals before this update are forgotten once.
- Made-up Host headers no longer fill the cache while `canonical` is not set.
- Taxonomy pages respect bolt-seo's `noindex`, and a singleton's `override_default` entry is read
  under the slug in its URL, like bolt-seo does.
- Static pages that share a template no longer get each other's translations.
- A route with a path per language (`path: { cs: /o-nas, en: /en/about-us }`) is one page with
  `hreflang` alternates, and `exclude_static_routes` and `static_route_lastmod` know it by its name.
- Static pages on another host are left out, and routes that require `https` get the right host.
- Each language is listed with its own images when the image field is localized.
- The homepage is listed when its record is not published, and only once when a template route
  replaces Bolt's.
- A record saved while a sitemap is being generated no longer stays missing until `max_age`.
- The sitemaps are dropped after a change also when `extensions:configure` has not been run.
- The file with the dates of removals can no longer be left half-written, and a warning is logged
  when it can't be written.

### Performance

- Records with sets and collections no longer cost a query for each of them.
- Saving a record generates only the sitemaps again that can show it. Uploads and relations drop
  none.
- A cached child sitemap, and a name that does not exist, no longer query the database.

### Development

- The database queries are tested on SQLite with Bolt's own entities.
- CI also tests the lowest supported versions.

## [1.1.8] - 2026-12-20

### Development

- Removed the `config.policy` exception for api-platform/core: the security fixes are now also in
  4.3.23, which bolt/core 6.1 allows, so the development install no longer needs it.
- PHPUnit 12 is allowed next to PHPUnit 11: Composer installs 12 on PHP 8.3 and newer, and 11 on
  PHP 8.2.

## [1.1.7] - 2026-12-20

### Changed

- Requires Twig 3.32 or newer (was 3.30). This rules out the Twig versions with the sandbox and
  autoescaping vulnerabilities fixed in 3.31.0 and 3.31.1. If your site has an older Twig,
  update with `-W` (`composer update tomvondracek/bolt-sitemap -W`), otherwise Composer keeps the extension at its current
  version.

### Development

- Development dependencies updated: Rector 2.9.7, ECS 13.3.27 and bolt-seo 2.4.

## [1.1.6] - 2026-12-11

### Development

- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.4.0,
  phpstan-deprecation-rules 2.0.7, phpstan-phpunit 2.1.11, phpstan-strict-rules 2.1.3,
  Rector 2.9.4, ECS 13.3.25 and extension-installer 1.4.4.
- Rector skips `DoctrineQueryBuilderSortDirectionRector`: the `\SortDirection` enum it writes
  comes from `symfony/polyfill-php86`, which only doctrine/orm 3.7+ requires, and Bolt allows
  doctrine/orm ^3.5. The sort directions stay strings.
- `StaticRoutes::TEMPLATE_CONTROLLER` is built from `TemplateController::class`; the value is the
  same.
- Composer 2.11 no longer installs bolt/core 6.1.10 for development: the api-platform/core
  versions it allows have security advisories, and the fix (4.4.11) needs Symfony 7.4.
  `config.policy` lets the development install use them until bolt/core allows the fix;
  `composer audit` still reports them. Sites that install the extension are not affected.

## [1.1.5] - 2026-11-23

### Development

- CI checks that every PHP file parses on each supported PHP version, runs
  `composer audit` and actionlint, and cancels the older run when a newer push
  arrives, like the other extensions.
- `SECURITY.md`, and `support` and `funding` in `composer.json`.

## [1.1.4] - 2026-11-22

### Changed

- The Composer package leaves out the tests, CI and tool configuration (`.gitattributes` with
  `export-ignore`).

### Fixed

- An image whose file name is `0` is listed; it was taken for an empty image field.

### Development

- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.3.7,
  phpstan-phpunit 2.1.2, phpstan-strict-rules 2.1.1 and Rector 2.8.5.
- ECS, PHPStan, PHPUnit and Rector use the same configuration as the other extensions.
- GitHub Actions are pinned to commit SHAs.

## [1.1.3] - 2026-11-21

### Changed

- Dependencies updated. The runtime requirements are unchanged; for
  development, PHPUnit 11.5.58 and ECS 13.3.23.
- Dependabot proposes updates to the Composer dependencies and GitHub Actions
  once a month.

## [1.1.2] - 2026-11-09

### Changed

- The documentation now says `human_view` is for development only: Google Search Console
  does not recognize the `<meta>` and `<script>` elements it adds and reports validation errors.

## [1.1.1] - 2026-10-30

### Changed

- Dependencies updated. The runtime requirements are unchanged; for development,
  PHPStan 2.3.4, phpstan-phpunit 2.1.1, phpstan-strict-rules 2.1.0, Rector 2.8.3,
  ECS 13.3.12 and PHPUnit 11.5.57.

## [1.1.0] - 2026-10-27

### Fixed

- The human view fits phone screens: the stylesheet adds an XHTML viewport `<meta>` to the
  sitemap and stacks the date under each URL, and the script shows each row as a card instead
  of a table that overflowed the screen.

## [1.0.0] - 2026-10-27

First release.

### Added

- `/sitemap.xml` as a sitemap index with one child sitemap per segment: the
  homepage, singletons and static routes (`/sitemap-main.xml`), each ContentType
  (`/sitemap-<slug>.xml`, split at `chunk_size` URLs) and configured taxonomies.
- One `<url>` per page and locale with complete, reciprocal `hreflang`
  alternates and `x-default`.
- Singletons at their slugless listing URL, with slugless alternates, and
  without a duplicate listing entry; a custom `record_route` is kept as is
  (from bolt/sitemap-extension#5).
- Static `TemplateController` routes with their `{_locale}` twins as
  alternates, `exclude_static_routes` and `static_route_lastmod` (from
  bolt/sitemap-extension#4, without the template file time as `<lastmod>`).
- Removal-aware `<lastmod>` for listing pages and child sitemaps, kept in
  `var/data/tomvondracek-sitemap.json`.
- Images from configurable image and imagelist fields (`image:loc` only).
- Optional bolt-seo support: with appolodev/bolt-seo installed, pages it marks
  `noindex` or gives another canonical URL are left out. It is never required;
  a contract test runs bolt-seo's own `Seo` class to keep the two in step.
- `application/xml`, `X-Robots-Tag: noindex`, content-hash ETag and 304; the
  generated XML is cached until content changes.
- An opt-in view for browsers without XSLT: `/sitemap.css`, `/sitemap-ui.js`,
  or your own files.
- `SitemapUrlsEvent` to add, remove or change URLs.

[Unreleased]: https://github.com/Vondry/bolt-sitemap/compare/v1.3.1...HEAD
[1.3.1]: https://github.com/Vondry/bolt-sitemap/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/Vondry/bolt-sitemap/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/Vondry/bolt-sitemap/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.8...v1.2.0
[1.1.8]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.7...v1.1.8
[1.1.7]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.6...v1.1.7
[1.1.6]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.5...v1.1.6
[1.1.5]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.4...v1.1.5
[1.1.4]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.3...v1.1.4
[1.1.3]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/Vondry/bolt-sitemap/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/Vondry/bolt-sitemap/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/Vondry/bolt-sitemap/releases/tag/v1.0.0
