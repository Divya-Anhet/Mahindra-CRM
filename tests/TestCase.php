<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['db']->connection();

        if (! $app->environment('testing')
            || $connection->getDriverName() !== 'mysql'
            || $connection->getDatabaseName() !== 'cai_mahindra_udo_test'
            || $connection->getConfig('username') !== 'udo_test'
            || $connection->selectOne('SELECT DATABASE() AS schema_name')->schema_name !== 'cai_mahindra_udo_test'
            || $connection->selectOne('SELECT @@session.time_zone AS tz')->tz !== '+00:00') {
            throw new RuntimeException('Phase 1 database tests require the isolated cai_mahindra_udo_test schema, udo_test user, and UTC session timezone.');
        }

        return $app;
    }
}
