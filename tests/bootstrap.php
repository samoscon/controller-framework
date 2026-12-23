<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/Fixtures/SqliteDomainFixtures.php';

if (!defined('_SALTRAND')) {
    define('_SALTRAND', 'controller-framework-phpunit-test-secret');
}

if (!defined('APP')) {
    define('APP', 'controllerframework_test');
}

if (!defined('_RAND')) {
    define('_RAND', 1000);
}
