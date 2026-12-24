<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Command;
use controllerframework\registry\CliRequest;
use controllerframework\registry\Registry;
use controllerframework\sessions\NoLoginRequired;
use controllerframework\members\Member as FrameworkMember;
use model\Member;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CommandBehaviorFixture extends Command
{
    public function doExecute(\controllerframework\registry\Request $request): int
    {
        return self::CMD_OK;
    }

    protected function getLevelOfLoginRequired(): void
    {
        $this->setLoginLevel(new NoLoginRequired());
    }

    public function exposedLoginChecks(FrameworkMember $member): int
    {
        return $this->loginChecks($member);
    }
}

final class ThrowingCommandFixture extends Command
{
    public function doExecute(\controllerframework\registry\Request $request): int
    {
        throw new RuntimeException('command failed');
    }

    protected function getLevelOfLoginRequired(): void
    {
        $this->setLoginLevel(new NoLoginRequired());
    }
}

final class CommandTest extends TestCase
{
    protected function setUp(): void
    {
        Registry::reset();
    }

    protected function tearDown(): void
    {
        Registry::reset();
    }

    public function testLoginChecksSelectsChangePasswordAdminAndOkStatuses(): void
    {
        $command = new CommandBehaviorFixture();
        $member = static fn (int $ownPassword, string $role): Member => Member::getInstance([
            'id' => 1,
            'ownpwd' => $ownPassword,
            'role' => $role,
        ]);

        self::assertSame(Command::CMD_CHANGE_PASSWORD, $command->exposedLoginChecks($member(0, 'U')));
        self::assertSame(Command::CMD_ADMIN, $command->exposedLoginChecks($member(1, 'A')));
        self::assertSame(Command::CMD_OK, $command->exposedLoginChecks($member(1, 'U')));
    }

    public function testCommandExceptionPropagatesWithoutSettingSuccessStatus(): void
    {
        $request = new CliRequest();
        $request->setCmdStatus(Command::CMD_DEFAULT);

        try {
            (new ThrowingCommandFixture())->execute($request);
            self::fail('Expected command exception to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('command failed', $exception->getMessage());
        }

        self::assertSame(Command::CMD_DEFAULT, $request->getCmdStatus());
    }
}
