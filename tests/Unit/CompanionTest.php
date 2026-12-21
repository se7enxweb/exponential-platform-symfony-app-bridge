<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Tests\Unit;

use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\SymfonyApp\Companion\AssertionCheck;
use Exponential\MultiKernel\SymfonyApp\Companion\VerifyExponentialIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;

/** The companion inside a Symfony application accepts what the bundle signs, and nothing else. */
final class CompanionTest extends TestCase
{
    private const string SECRET = 'symfony-companion-secret-32-byte';

    protected function setUp(): void
    {
        putenv('EXP_MKB_INSTANCE=shop');
        putenv('EXP_MKB_KEYS=' . json_encode(['k1' => base64_encode(self::SECRET)]));
        putenv('EXP_MKB_USERS');
        putenv('EXP_MKB_APPLY_ROLES');
    }

    protected function tearDown(): void
    {
        foreach (['EXP_MKB_INSTANCE', 'EXP_MKB_KEYS', 'EXP_MKB_USERS', 'EXP_MKB_APPLY_ROLES'] as $name) {
            putenv($name);
        }
    }

    private static function token(string $aud = 'shop', string $secret = self::SECRET, string $path = '/cart'): string
    {
        return (new AssertionSigner(new KeyRing(['k1' => $secret])))->sign(new Identity('14', 'editor@example.com', ['editor', 'member']), $aud, 'POST', $path, 'qty=1', 'rid');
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

    #[DataProvider('refusals')]
    public function testRefusals(string $token, string $path, string $body, string $message): void
    {
        $this->expectExceptionMessage($message);
        AssertionCheck::verify($token, 'POST', $path, $body, ['k1' => self::SECRET], 'shop');
    }

    private static function event(string $token, string $path = '/cart'): RequestEvent
    {
        $request = Request::create('https://shop.example.com' . $path, 'POST', [], [], [], [], 'qty=1');
        $request->headers->set(VerifyExponentialIdentity::HEADER, $token);

        return new RequestEvent(new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response
            {
                return new \Symfony\Component\HttpFoundation\Response();
            }
        }, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    /** MKB-R14: the asserted user is signed in for the request with the mapped roles on top of its own. */
    public function testSignsTheUserInWithTheMappedRoles(): void
    {
        $tokens = new TokenStorage();
        $users = new InMemoryUserProvider(['editor@example.com' => ['password' => '', 'roles' => ['ROLE_USER']]]);
        $event = self::event(self::token(path: '/cart'));
        (new VerifyExponentialIdentity($tokens, $users))->onKernelRequest($event);

        self::assertFalse($event->getRequest()->headers->has(VerifyExponentialIdentity::HEADER), 'the header never reaches the application');
        self::assertSame(['editor', 'member'], $event->getRequest()->attributes->get('_exp_mkb_roles'));
        $token = $tokens->getToken();
        self::assertNotNull($token);
        self::assertInstanceOf(InMemoryUser::class, $token->getUser());
        self::assertSame(['ROLE_USER', 'ROLE_EDITOR', 'ROLE_MEMBER'], $token->getRoleNames());
    }

    public function testReplayIsRefusedAcrossThePool(): void
    {
        $pool = new \Symfony\Component\Cache\Adapter\ArrayAdapter();
        $token = self::token();
        $users = new InMemoryUserProvider(['editor@example.com' => ['password' => '']]);
        $first = new TokenStorage();
        (new VerifyExponentialIdentity($first, $users, 'main', $pool))->onKernelRequest(self::event($token));
        self::assertNotNull($first->getToken());
        // Another worker: its own static memory, the same pool cache.
        $second = new TokenStorage();
        (new VerifyExponentialIdentity($second, $users, 'main', $pool))->onKernelRequest(self::event($token));
        self::assertNull($second->getToken());
    }

    public function testRolesOffAndSeparateUsers(): void
    {
        putenv('EXP_MKB_APPLY_ROLES=0');
        $tokens = new TokenStorage();
        $users = new InMemoryUserProvider(['editor@example.com' => ['password' => '', 'roles' => ['ROLE_USER']]]);
        (new VerifyExponentialIdentity($tokens, $users))->onKernelRequest(self::event(self::token()));
        self::assertSame(['ROLE_USER'], $tokens->getToken()?->getRoleNames());

        putenv('EXP_MKB_USERS=separate');
        $tokens = new TokenStorage();
        (new VerifyExponentialIdentity($tokens, $users))->onKernelRequest(self::event(self::token()));
        self::assertNull($tokens->getToken());
    }

    public function testUnknownUserOrBadTokenSignsNobodyIn(): void
    {
        $tokens = new TokenStorage();
        (new VerifyExponentialIdentity($tokens, new InMemoryUserProvider([])))->onKernelRequest(self::event(self::token()));
        self::assertNull($tokens->getToken());

        $event = self::event(self::token('blog'));
        (new VerifyExponentialIdentity($tokens, new InMemoryUserProvider(['editor@example.com' => ['password' => '']])))->onKernelRequest($event);
        self::assertNull($tokens->getToken());
        self::assertFalse($event->getRequest()->attributes->has('_exp_mkb_login'));
    }
}
