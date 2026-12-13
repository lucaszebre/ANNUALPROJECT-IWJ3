<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * RefreshDatabase and DatabaseTruncation empty the database: stop before they run if it is
     * not a test database (#96: the dev database was wiped when the app container's
     * DB_DATABASE won over phpunit.xml).
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (! str_ends_with($database, '_testing')) {
            throw new RuntimeException("Refusing to run the tests on the database [{$database}]: its name must end with _testing.");
        }

        return parent::setUpTraits();
    }
}
