<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\registry\CliRequest;
use controllerframework\registry\HttpRequest;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    private array $originalServer;
    private array $originalRequest;

    protected function setUp(): void
    {
        $this->originalServer = $_SERVER;
        $this->originalRequest = $_REQUEST;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        $_REQUEST = $this->originalRequest;
    }

    public function testHttpRequestLoadsPropertiesAndPath(): void
    {
        $_REQUEST = ['search' => 'home', 'page' => '2'];
        $_SERVER['PATH_INFO'] = '/catalog';

        $request = new HttpRequest();

        self::assertSame('/catalog', $request->getPath());
        self::assertSame('home', $request->get('search'));
        self::assertSame('2', $request->get('page'));
    }

    public function testHttpRequestDefaultsPathToRoot(): void
    {
        unset($_SERVER['PATH_INFO']);
        $_REQUEST = [];

        self::assertSame('/', (new HttpRequest())->getPath());
    }

    public function testCliRequestParsesPathAndKeyValueArguments(): void
    {
        $_SERVER['argv'] = ['framework.php', 'path:/jobs', 'search=queue', 'value=with=equals'];

        $request = new CliRequest();

        self::assertSame('/jobs', $request->getPath());
        self::assertSame('queue', $request->get('search'));
        self::assertSame('with=equals', $request->get('value'));
    }

    public function testGetNullAndFalsyProperties(): void
    {
        $_REQUEST = ['nullValue' => null, 'falseValue' => false, 'zeroValue' => 0];
        $request = new HttpRequest();

        self::assertNull($request->get('missing'));
        self::assertNull($request->get('nullValue'));
        self::assertFalse($request->get('falseValue'));
        self::assertSame(0, $request->get('zeroValue'));
    }

    public function testCliRequestUsesLastPathArgument(): void
    {
        $_SERVER['argv'] = ['framework.php', 'path:/first', 'path:/last'];

        self::assertSame('/last', (new CliRequest())->getPath());
    }

    public function testRequestFeedbackAndCommandStatusCanBeReset(): void
    {
        $_SERVER['argv'] = ['framework.php'];
        $request = new CliRequest();
        $request->addFeedback('one');
        $request->addFeedback('two');
        $request->setCmdStatus(7);

        self::assertSame("one\ntwo", $request->getFeedbackString());
        self::assertSame(7, $request->getCmdStatus());

        $request->clearFeedback();
        self::assertSame([], $request->getFeedback());
    }
}
