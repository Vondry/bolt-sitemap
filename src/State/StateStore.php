<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\State;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Remembers when the set of URLs in a sitemap, or the set of records on a listing
 * page, last changed, so a removal moves `<lastmod>` forward too. The newest
 * `<lastmod>` of the remaining URLs alone misses removals.
 *
 * Kept in a small JSON file next to Bolt's own data, outside the cache, so
 * `cache:clear` doesn't forget it. A set seen for the first time has no known
 * change date: nothing is invented, the URLs' own dates apply. The same goes for a
 * file that can't be written, which is logged.
 */
final class StateStore
{
    private bool $logged = false;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/data/tomvondracek-sitemap.json')]
        private readonly string $file,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * When the set identified by `$key` last changed, given its current
     * fingerprint; `$now` when it changed just now, null when it was never seen
     * before.
     *
     * @param string|null $formerKey the name the same set had before, read while the new one is unknown
     */
    public function changedAt(string $key, string $fingerprint, DateTimeInterface $now, ?string $formerKey = null): ?DateTimeImmutable
    {
        $directory = dirname($this->file);
        if (! is_dir($directory) && ! @mkdir($directory, 0o775, true) && ! is_dir($directory)) {
            return $this->unknown();
        }

        // A file of its own: write() replaces the other one.
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false) {
            return $this->unknown();
        }

        try {
            flock($lock, LOCK_EX);

            $state = $this->read();
            $entry = $state[$key] ?? null;
            $former = $formerKey === null ? null : $state[$formerKey] ?? null;
            if ($entry === null && $former !== null && $former['fingerprint'] === $fingerprint) {
                $entry = $former;
            }

            if ($entry !== null && $entry['fingerprint'] === $fingerprint) {
                return self::date($entry['changedAt']);
            }

            $changedAt = $entry === null ? null : DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone('UTC'));
            $state[$key] = [
                'fingerprint' => $fingerprint,
                'changedAt' => $changedAt?->format(DateTimeInterface::ATOM),
            ];

            // A date that is not kept would be another one on the next request.
            return $this->write($state) ? $changedAt : $this->unknown();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return array<string, array{fingerprint: string, changedAt: string|null}>
     */
    private function read(): array
    {
        $json = is_file($this->file) ? @file_get_contents($this->file) : false;
        $decoded = is_string($json) && $json !== '' ? json_decode($json, true) : null;

        $state = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $entry) {
            if (is_array($entry) && is_string($entry['fingerprint'] ?? null)) {
                $state[(string) $key] = [
                    'fingerprint' => $entry['fingerprint'],
                    'changedAt' => is_string($entry['changedAt'] ?? null) ? $entry['changedAt'] : null,
                ];
            }
        }

        return $state;
    }

    /**
     * Replaces the file in one step, so a full disk or a killed process never leaves
     * half of it.
     *
     * @param array<string, array{fingerprint: string, changedAt: string|null}> $state
     */
    private function write(array $state): bool
    {
        ksort($state);
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        $temporary = $this->file . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, $json) === mb_strlen($json) && @rename($temporary, $this->file)) {
            return true;
        }

        @unlink($temporary);

        return false;
    }

    private function unknown(): null
    {
        if (! $this->logged) {
            $this->logged = true;
            $this->logger->warning('Sitemap: {file} cannot be written, so removed URLs do not change `<lastmod>`.', [
                'file' => $this->file,
            ]);
        }

        return null;
    }

    private static function date(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }
}
