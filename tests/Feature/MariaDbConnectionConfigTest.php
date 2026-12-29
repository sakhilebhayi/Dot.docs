<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Mysql;
use Tests\TestCase;

/** A change waits for its turn; MariaDB's own limit would hold a web worker for 50 seconds. */
class MariaDbConnectionConfigTest extends TestCase
{
    public function test_a_change_waits_ten_seconds_for_its_turn_at_most(): void
    {
        $first = PHP_VERSION_ID >= 80500 ? Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND;

        foreach (['mysql', 'mariadb'] as $connection) {
            $this->assertSame('set session innodb_lock_wait_timeout = 10', config("database.connections.{$connection}.options")[$first]);
        }
    }

    public function test_the_database_keeps_to_it_with_the_other_settings_of_the_connection(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Only MariaDB has these settings.');
        }

        $set = DB::selectOne('select @@session.innodb_lock_wait_timeout as turn_wait, @@session.time_zone as clock_zone, @@session.tx_isolation as isolation_rule');

        $this->assertSame([10, '+00:00', 'READ-COMMITTED'], [(int) $set->turn_wait, $set->clock_zone, $set->isolation_rule]);
    }
}
