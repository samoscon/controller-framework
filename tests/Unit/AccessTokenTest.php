<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\security\AccessToken;
use PHPUnit\Framework\TestCase;

final class AccessTokenTest extends TestCase
{
    public function testGeneratedTokenValidatesForMatchingPurposeAndIdentifier(): void
    {
        $token = AccessToken::generate('download', 'file-42');

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        self::assertTrue(AccessToken::validate('download', 'file-42', $token));
    }

    public function testTokenDoesNotValidateForDifferentPurposeOrIdentifier(): void
    {
        $token = AccessToken::generate('download', 'file-42');

        self::assertFalse(AccessToken::validate('preview', 'file-42', $token));
        self::assertFalse(AccessToken::validate('download', 'file-43', $token));
        self::assertFalse(AccessToken::validate('download', 'file-42', 'invalid'));
    }
}
