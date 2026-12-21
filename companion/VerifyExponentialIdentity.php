<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Companion;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Event subscriber for proxy mode: applies the identity the Exponential platform signed for this
 * request. It has no dependency on the platform's code, so `exponential:kernel:add symfony-app`
 * copies it into the application (src/EventSubscriber) where autoconfiguration registers it.
 *
 * Settings (environment): EXP_MKB_INSTANCE, EXP_MKB_KEYS_FILE (JSON key id => base64 secret) or
 * EXP_MKB_KEYS, EXP_MKB_USERS (platform-master, separate), EXP_MKB_APPLY_ROLES (default 1).
 *
 * The claims go to the request (`_exp_mkb_login`, `_exp_mkb_roles`). With the application's
 * security in place, the login is signed in for this request only (no session), its roles being
 * the user's own plus the asserted ones as ROLE_<NAME> (the instance's role map, MKB-R14, R17).
 * Anything unsigned or badly signed is ignored and logged, never believed. With the application's
 * cache (cache.app), a replayed assertion is refused across the whole pool, not only per worker.
 */
final class VerifyExponentialIdentity implements EventSubscriberInterface
{
    public const HEADER = 'X-Exp-Kernel-Identity';

    /** @param UserProviderInterface<\Symfony\Component\Security\Core\User\UserInterface>|null $users */
    public function __construct(
        private readonly ?TokenStorageInterface $tokens = null,
        private readonly ?UserProviderInterface $users = null,
        private readonly string $firewall = 'main',
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the firewall (8): the asserted reader replaces what the firewall found.
        return [KernelEvents::REQUEST => ['onKernelRequest', 7]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $token = $request->headers->get(self::HEADER);
        $request->headers->remove(self::HEADER);
        if (!$event->isMainRequest() || null === $token || '' === $token) {
            return;
        }
        $cache = $this->cache;
        $remember = null === $cache ? null : static function (string $nonce, int $until) use ($cache): bool {
            $item = $cache->getItem('exp_mkb_nonce_' . hash('sha256', $nonce));
            if ($item->isHit()) {
                return false;
            }
            $cache->save($item->set(1)->expiresAfter(max(1, $until - time())));

            return true;
        };
        try {
            $claims = AssertionCheck::verify($token, $request->getMethod(), $request->getPathInfo(), (string) $request->getContent(), AssertionCheck::keysFromEnvironment(), (string) getenv('EXP_MKB_INSTANCE'), null, $remember);
        } catch (\RuntimeException $e) {
            error_log('exp-mkb-companion: identity refused: ' . $e->getMessage());

            return;
        }
        $login = isset($claims['login']) ? (string) $claims['login'] : null;
        $roles = '0' === (string) getenv('EXP_MKB_APPLY_ROLES') ? [] : array_values(array_unique(array_map('strval', (array) ($claims['roles'] ?? []))));
        $request->attributes->set('_exp_mkb_login', $login);
        $request->attributes->set('_exp_mkb_roles', $roles);
        if (null === $login || 'separate' === (getenv('EXP_MKB_USERS') ?: 'platform-master') || null === $this->tokens || null === $this->users) {
            return;
        }
        try {
            $user = $this->users->loadUserByIdentifier($login);
        } catch (\Throwable) {
            return;
        }
        $granted = $user->getRoles();
        foreach ($roles as $role) {
            $granted[] = 'ROLE_' . strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $role));
        }
        $this->tokens->setToken(new UsernamePasswordToken($user, $this->firewall, array_values(array_unique($granted))));
    }
}
