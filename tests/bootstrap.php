<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

if (!defined('_SALTRAND')) {
    define('_SALTRAND', 'controller-framework-phpunit-test-secret');
}
