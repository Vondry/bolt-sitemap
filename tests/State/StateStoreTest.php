<?php

declare(strict_types=1);

namespace Tomvondracek\Sitemap\Tests\State;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Tomvondracek\Sitemap\State\StateStore;
use Tomvondracek\Sitemap\Tests\Fixtures\MemoryLogger;

final class StateStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/bolt-sitemap-state-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testFirstSightHasNoChangeDate(): void
    {
        self::assertNull($this->store()->changedAt('sitemap:pages', 'abc', new DateTimeImmutable('2026-10-01')));
        self::assertNull($this->store()->changedAt('sitemap:pages', 'abc', new DateTimeImmutable('2026-10-02')), 'still unknown while nothing changed');
    }

    public function testAChangeIsRememberedUntilTheNextOne(): void
    {
        $store = $this->store();
        $store->changedAt('sitemap:pages', 'abc', new DateTimeImmutable('2026-10-01'));

        $changed = $store->changedAt('sitemap:pages', 'abd', new DateTimeImmutable('2026-10-02 10:00:00+02:00'));
        self::assertSame('2026-10-02T08:00:00+00:00', $changed?->format(DATE_ATOM));

        $later = $this->store()->changedAt('sitemap:pages', 'abd', new DateTimeImmutable('2026-10-05'));
        self::assertSame('2026-10-02T08:00:00+00:00', $later?->format(DATE_ATOM), 'kept in the file, across instances');

        self::assertNull($store->changedAt('listing:pages', 'abd', new DateTimeImmutable('2026-10-05')), 'keys are independent');
    }

    public function testCorruptFileStartsOver(): void
    {
        mkdir($this->dir, 0o777, true);
        file_put_contents($this->dir . '/state.json', '{"sitemap:pages": "x", "other": {"fingerprint": "a", "changedAt": "garbage"}}');

        self::assertNull($this->store()->changedAt('sitemap:pages', 'abc', new DateTimeImmutable('2026-10-01')));
        self::assertNull($this->store()->changedAt('other', 'a', new DateTimeImmutable('2026-10-01')), 'an unreadable date is unknown');
    }

    public function testUnwritableLocationKnowsNothing(): void
    {
        mkdir($this->dir, 0o777, true);
        file_put_contents($this->dir . '/file', '');

        $store = new StateStore($this->dir . '/file/state.json');

        self::assertNull($store->changedAt('sitemap:pages', 'abc', new DateTimeImmutable('2026-10-01')));
    }

    private function store(): StateStore
    {
        return new StateStore($this->dir . '/state.json');
    }

    public function testAnUnwritableLocationIsLoggedOnce(): void
    {
        mkdir($this->dir, 0o777, true);
        file_put_contents($this->dir . '/file', '');
        $logger = new MemoryLogger();
        $store = new StateStore($this->dir . '/file/state.json', $logger);

        $store->changedAt('sitemap:pages', 'abc', new DateTimeImmutable('2026-10-01'));
        $store->changedAt('sitemap:articles', 'abc', new DateTimeImmutable('2026-10-01'));

        self::assertCount(1, $logger->messages);
        self::assertStringContainsString('/state.json', $logger->texts[0]);
    }

    /**
     * A full disk, or a process that is killed: the old file stays, and no date is made up.
     */
    public function testAFailedWriteLeavesTheOldFile(): void
    {
        $this->store()
            ->changedAt('sitemap:pages', 'abc', new DateTimeImmutable('2026-10-01'));
        $before = file_get_contents($this->dir . '/state.json');
        $logger = new MemoryLogger();

        chmod($this->dir, 0o555);
        try {
            $changed = (new StateStore($this->dir . '/state.json', $logger))->changedAt('sitemap:pages', 'abd', new DateTimeImmutable('2026-10-02'));
        } finally {
            chmod($this->dir, 0o755);
        }

        self::assertSame($before, file_get_contents($this->dir . '/state.json'));
        self::assertNull($changed);
        self::assertCount(1, $logger->messages);
    }

    public function testNoTemporaryFileIsLeft(): void
    {
        $this->store()
            ->changedAt('sitemap:pages', 'abc', new DateTimeImmutable('2026-10-01'));

        self::assertSame(['state.json', 'state.json.lock'], array_values(array_diff((array) scandir($this->dir), ['.', '..'])));
    }
}
