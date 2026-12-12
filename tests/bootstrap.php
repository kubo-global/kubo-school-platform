<?php

// The test database is a sqlite file (config/database.php, connection
// "testing"); sqlite refuses to open one that does not exist yet.
require __DIR__.'/../vendor/autoload.php';

$database = getenv('DB_TESTING_SQLITE') ?: __DIR__.'/../database/testing.sqlite';
if ($database !== ':memory:' && ! file_exists($database)) {
    touch($database);
}
