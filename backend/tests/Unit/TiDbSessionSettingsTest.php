<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * TiDB Cloud fails some OR + GROUP BY queries (the Approval Board's) with
 * "Can't find column _tidb_rowid" under an index-merge plan, so TiDB sessions
 * switch index merge off. Plain MySQL must never receive the TiDB-only setting.
 */
class TiDbSessionSettingsTest extends TestCase
{
    private function mysqlOptionsFor(string $host): array
    {
        $old = getenv('DB_HOST');
        putenv("DB_HOST={$host}");
        $_ENV['DB_HOST'] = $_SERVER['DB_HOST'] = $host;
        try {
            return (require config_path('database.php'))['connections']['mysql']['options'];
        } finally {
            $old === false ? putenv('DB_HOST') : putenv("DB_HOST={$old}");
            unset($_ENV['DB_HOST'], $_SERVER['DB_HOST']);
        }
    }

    public function test_tidb_sessions_turn_off_index_merge(): void
    {
        $options = $this->mysqlOptionsFor('gateway01.us-west-2.prod.aws.tidbcloud.com');
        $this->assertSame('SET SESSION tidb_enable_index_merge = OFF', $options[\PDO::MYSQL_ATTR_INIT_COMMAND] ?? null);
    }

    public function test_plain_mysql_gets_no_tidb_setting(): void
    {
        $options = $this->mysqlOptionsFor('127.0.0.1');
        $this->assertArrayNotHasKey(\PDO::MYSQL_ATTR_INIT_COMMAND, $options);
    }
}
