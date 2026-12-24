<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\AjaxRenderComponent;
use controllerframework\controllers\Conf;
use controllerframework\controllers\DatarequestRenderComponent;
use controllerframework\controllers\ForwardRenderComponent;
use controllerframework\registry\CliRequest;
use controllerframework\registry\Registry;
use controllerframework\registry\Request;
use PHPUnit\Framework\TestCase;

final class ForwardCaptureRequest extends Request
{
    public ?string $forwardedPath = null;

    public function init(): void
    {
    }

    public function forward(string $path): void
    {
        $this->forwardedPath = $path;
    }
}

final class RenderComponentTest extends TestCase
{
    public function testDatarequestFactoryBuildsAjaxRenderer(): void
    {
        self::assertInstanceOf(AjaxRenderComponent::class, DatarequestRenderComponent::init('Ajax'));
    }

    public function testAjaxRendererOutputsJsonResults(): void
    {
        $request = new CliRequest();
        $request->set('results', ['ok' => true, 'count' => 3]);

        ob_start();
        try {
            (new AjaxRenderComponent())->render($request);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame('{"ok":true,"count":3}', $output);
        self::assertSame(['ok' => true, 'count' => 3], $request->get('results'));
    }

    public function testAjaxRendererUsesFallbackWhenResultsAreNotAnArray(): void
    {
        $request = new CliRequest();
        $request->set('results', 'invalid');

        ob_start();
        try {
            (new AjaxRenderComponent())->render($request);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame('["No results"]', $output);
        self::assertSame(['No results'], $request->get('results'));
    }

    public function testAjaxRendererHandlesJsonEncodingFailure(): void
    {
        $request = new CliRequest();
        $request->set('results', ["invalid\xB1utf8"]);

        ob_start();
        try {
            (new AjaxRenderComponent())->render($request);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertIsString($output);
        self::assertSame(["invalid\u{FFFD}utf8"], json_decode($output, true));
        self::assertSame(JSON_ERROR_NONE, json_last_error());
    }

    public function testForwardUsesRootWhenConfiguredPrefixIsEmpty(): void
    {
        Registry::reset();
        Registry::instance()->setAppConfig(new Conf(['forwardpath' => '']));
        $request = new ForwardCaptureRequest();
        $request->set('forwardqueryparams', ['page' => 2]);

        try {
            (new ForwardRenderComponent('/next'))->render($request);
            self::assertSame('/next?page=2', $request->forwardedPath);
        } finally {
            Registry::reset();
        }
    }
}
