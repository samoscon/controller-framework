<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Conf;
use PHPUnit\Framework\TestCase;

final class ConfTest extends TestCase
{
    public function testGetsConfiguredValuesAndReturnsNullForUnknownKeys(): void
    {
        $conf = new Conf(['environment' => 'test', 'enabled' => false]);

        self::assertSame('test', $conf->get('environment'));
        self::assertFalse($conf->get('enabled'));
        self::assertNull($conf->get('missing'));
    }

    public function testSetsAndReplacesValues(): void
    {
        $conf = new Conf();
        $conf->set('name', 'first');
        $conf->set('name', 'second');

        self::assertSame('second', $conf->get('name'));
    }
}
