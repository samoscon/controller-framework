<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\AjaxRenderComponent;
use controllerframework\controllers\DatarequestRenderComponent;
use controllerframework\registry\CliRequest;
use PHPUnit\Framework\TestCase;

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
}
