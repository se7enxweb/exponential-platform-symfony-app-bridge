# Exponential Platform Symfony app bridge

Symfony applications inside Exponential Platform: Symfony 6.4, 7 and 8 apps in-process next to the platform (shared Symfony, own kernel and container) or proxied with their own PHP-FPM pool. Signed identity subscriber with mapped roles, bin/console through exponential:kernel:run, cache tags shared with the platform, conformance tested.

`se7enxweb/exponential-platform-symfony-app-bridge` adds Symfony applications to the Exponential
Platform Multi-Kernel Bridge (MKB, `se7enxweb/exponential-platform-multi-kernel-bundle`).

> **Status:** released as `1.4.0.0` (2026-12-21; later fixes count the last position, `1.4.0.1`); the
> branch head is on Packagist as `6.x-dev`. Branch `6.x` targets
> Exponential Platform DXP 6.x (Synergy 8.2, PHP 8.4+), where Symfony 8 applications run in-process
> (WP0 gate "symfony-app-bundles" passed) and Symfony 6.4 and 7 applications are proxied.

This package never requires the application's bundles (FrameworkBundle and Security are dev
dependencies for the tests only).

## Modes

**In-process** (`Kernel\SymfonyAppKernel`): the application shares the platform's Symfony and keeps
its own kernel, container, cache and logs under its root. Its kernel class lives in its own namespace,
never `App` (that is the platform's); its PSR-4 prefixes join the platform's autoloader. The kernel
boots on first use and stays booted; every call runs inside the bundle's `StateGuard`, so the
application's environment (APP_SECRET, APP_ENV ...) exists only inside it. Platform session and
login cookies never reach the application; `reset()` shuts the kernel down.

**Proxy**: the application in its own Composer project and PHP-FPM pool. The companion subscriber
(`companion/VerifyExponentialIdentity.php`, standalone, copied into `src/EventSubscriber`) verifies
the platform's signed identity and, with the application's security in place, signs the user in for
the request only: its own roles plus the instance's mapped roles as `ROLE_<NAME>` (MKB-R14). The
claims are also on the request (`_exp_mkb_login`, `_exp_mkb_roles`). `EXP_MKB_APPLY_ROLES=0` turns
the roles off; `EXP_MKB_USERS=separate` keeps the application's users apart.

## kernel:add

`exponential:kernel:add symfony-app` plans and applies (`Add\SymfonyAppAddSteps`):

- in-process: a micro-kernel skeleton under `symfony-app/<name>` in the namespace `Mkb<Name>`,
  an APP_SECRET file; nothing is installed, the platform's Symfony is used;
- proxy: `composer create-project symfony/skeleton --no-scripts` into `symfony-app/<name>`, the
  companion, the PHP-FPM pool under `var/multi-kernel/system/<name>/`, the signing key file.

Secrets are files under `var/multi-kernel/secrets/` (0640), referenced through environment
variables the command names; never values in configuration.

`exponential:kernel:run <name> -- <args>` runs the application's `bin/console` (a console shim for
an in-process application).

## Tests

```bash
vendor/bin/phpunit
```

CI checks out the bundle and the profile from their public GitHub repositories.

## Code quality

PHPStan level 8 (`phpstan.neon.dist`) and the Symfony coding standard
(`.php-cs-fixer.dist.php`), both in CI next to the tests.

## License

GPL-2.0-or-later. See `LICENSE`.
