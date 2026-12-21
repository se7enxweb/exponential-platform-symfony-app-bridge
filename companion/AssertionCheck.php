<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Companion;

/**
 * Verifies the platform's identity assertion (compact JWS, HS256, `exp-mkb-identity+jwt`): key id,
 * signature, audience, lifetime (at most 30 s), request binding and replay. Standalone on purpose:
 * it runs inside the Symfony application, which does not have the platform's code.
 */
final class AssertionCheck
{
    private const MAX_TTL = 30;
    private const LEEWAY = 5;

    /** @var array<string, int> nonce => expiry, per process */
    private static array $nonces = [];

    /** @return array<string, string> key id => raw secret */
    public static function keysFromEnvironment(): array
    {
        $file = getenv('EXP_MKB_KEYS_FILE');
        $json = \is_string($file) && is_readable($file) ? (string) file_get_contents($file) : (string) (getenv('EXP_MKB_KEYS') ?: '{}');
        $keys = [];
        foreach ((array) json_decode($json, true) as $id => $secret) {
            $raw = base64_decode((string) $secret, true);
            if (false !== $raw && \strlen($raw) >= 32) {
                $keys[(string) $id] = $raw;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, string> $keys
     *
     * @return array<string, mixed>
     */
    public static function verify(string $token, string $method, string $path, string $body, array $keys, string $audience, ?int $now = null, ?\Closure $remember = null): array
    {
        $now ??= time();
        $parts = explode('.', $token);
        if (3 !== \count($parts)) {
            throw new \RuntimeException('malformed');
        }
        $header = json_decode(self::b64($parts[0]), true);
        if (!\is_array($header) || 'HS256' !== ($header['alg'] ?? null) || 'exp-mkb-identity+jwt' !== ($header['typ'] ?? null)) {
            throw new \RuntimeException('unsupported header');
        }
        $key = $keys[(string) ($header['kid'] ?? '')] ?? null;
        if (null === $key) {
            throw new \RuntimeException('unknown key id');
        }
        if (!hash_equals(hash_hmac('sha256', $parts[0] . '.' . $parts[1], $key, true), self::b64($parts[2]))) {
            throw new \RuntimeException('bad signature');
        }
        $c = json_decode(self::b64($parts[1]), true);
        if (!\is_array($c) || ($c['aud'] ?? null) !== $audience) {
            throw new \RuntimeException('wrong audience');
        }
        $iat = (int) ($c['iat'] ?? 0);
        $exp = (int) ($c['exp'] ?? 0);
        if ($exp - $iat > self::MAX_TTL || $iat > $now + self::LEEWAY || $exp < $now - self::LEEWAY) {
            throw new \RuntimeException('expired');
        }
        $req = (array) ($c['req'] ?? []);
        $bh = rtrim(strtr(base64_encode(hash('sha256', $body, true)), '+/', '-_'), '=');
        if (($req['m'] ?? null) !== strtoupper($method) || ($req['p'] ?? null) !== $path || !hash_equals((string) ($req['bh'] ?? ''), $bh)) {
            throw new \RuntimeException('bound to another request');
        }
        $nonce = (string) ($c['nonce'] ?? '');
        $remember ??= static function (string $nonce, int $until) use ($now): bool {
            foreach (self::$nonces as $n => $t) {
                if ($t < $now) {
                    unset(self::$nonces[$n]);
                }
            }
            if (isset(self::$nonces[$nonce])) {
                return false;
            }
            self::$nonces[$nonce] = $until;

            return true;
        };
        if ('' === $nonce || !$remember($nonce, $exp + self::LEEWAY)) {
            throw new \RuntimeException('replayed');
        }

        return $c;
    }

    private static function b64(string $data): string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - \strlen($data) % 4) % 4), true);
        if (false === $decoded) {
            throw new \RuntimeException('not base64url');
        }

        return $decoded;
    }
}
