<?php

namespace Tests\Feature\Operations;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Audit P-01: the main SQLite file runs in WAL with synchronous=NORMAL, like the intel store, so the web, the scheduler
 * and the queue worker can read while one of them writes. Tests use :memory: (which has no WAL), so this checks the
 * configured connection against a real temporary file.
 */
class SqliteJournalModeTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'dot-analytics-wal-');
    }

    protected function tearDown(): void
    {
        DB::purge('wal_probe');
        foreach ([$this->file, $this->file.'-wal', $this->file.'-shm'] as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_the_default_sqlite_connection_defaults_to_wal_and_normal_sync(): void
    {
        $this->assertSame('wal', config('database.connections.sqlite.journal_mode'));
        $this->assertSame('normal', config('database.connections.sqlite.synchronous'));
        $this->assertSame(15000, config('database.connections.sqlite.busy_timeout'));
        $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));
    }

    public function test_a_file_database_on_the_default_connection_reports_wal(): void
    {
        config(['database.connections.wal_probe' => array_merge(
            config('database.connections.sqlite'),
            ['database' => $this->file, 'url' => null],
        )]);

        $connection = DB::connection('wal_probe');

        $this->assertSame('wal', strtolower((string) $connection->selectOne('PRAGMA journal_mode')->journal_mode));
        // 1 = NORMAL
        $this->assertSame(1, (int) $connection->selectOne('PRAGMA synchronous')->synchronous);
    }

    public function test_the_intel_store_also_runs_in_wal(): void
    {
        $this->assertSame('wal', config('database.connections.intel.journal_mode'));
        $this->assertSame('normal', config('database.connections.intel.synchronous'));
    }
}
