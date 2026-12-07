<?php

namespace Tests\Feature;

use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

class DatabaseConnectionConfigurationTest extends TestCase
{
    #[RequiresPhpExtension('pdo_mysql')]
    public function test_mysql_emulates_prepared_statements_without_allowing_stacked_queries(): void
    {
        $options = config('database.connections.mysql.options');

        $this->assertTrue($options[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertFalse($options[Mysql::ATTR_MULTI_STATEMENTS]);
    }
}
