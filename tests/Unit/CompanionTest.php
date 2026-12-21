<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Tests\Unit;

use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\SymfonyApp\Companion\AssertionCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The standalone check inside a Symfony application accepts what the bundle signs, and nothing else. */
final class CompanionTest extends TestCase
{
    /**
     * @var string
     */
    private const SECRET = 'symfony-companion-secret-32-byte';

    private static function token(string $aud = 'shop', string $secret = self::SECRET): string
    {
        return (new AssertionSigner(new KeyRing(['k1' => $secret])))->sign(new Identity('14', 'editor@example.com', ['editor', 'member']), $aud, 'POST', '/cart', 'qty=1', 'rid');
    }

    public function testAcceptsTheBundleSignature(): void
    {
        $claims = AssertionCheck::verify(self::token(), 'POST', '/cart', 'qty=1', ['k1' => self::SECRET], 'shop');
        self::assertSame('14', $claims['sub']);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function refusals(): iterable
    {
        yield 'other audience' => [self::token('blog'), '/cart', 'qty=1', 'wrong audience'];
        yield 'other key' => [self::token('shop', str_repeat('x', 32)), '/cart', 'qty=1', 'bad signature'];
        yield 'other body' => [self::token(), '/cart', 'qty=9', 'bound to another request'];
        yield 'garbage' => ['a.b', '/cart', 'qty=1', 'malformed'];
    }

    /**
     * @dataProvider refusals
     */
    public function testRefusals(string $token, string $path, string $body, string $message): void
    {
        $this->expectExceptionMessage($message);
        AssertionCheck::verify($token, 'POST', $path, $body, ['k1' => self::SECRET], 'shop');
    }

    public function testReplay(): void
    {
        $token = self::token();
        AssertionCheck::verify($token, 'POST', '/cart', 'qty=1', ['k1' => self::SECRET], 'shop');
        $this->expectExceptionMessage('replayed');
        AssertionCheck::verify($token, 'POST', '/cart', 'qty=1', ['k1' => self::SECRET], 'shop');
    }
}
