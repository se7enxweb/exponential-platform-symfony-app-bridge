# Changelog

## 1.4.0.0 (2026-12-21)

The first release of this branch.

- Added: In-process Symfony application kernel: own kernel class outside the platform's namespace,
  lazy boot, environment kept inside the state guard, platform cookies filtered out, mount prefix
  stripping, reset() shuts the kernel down.
- Added: Kernel factory, add, run and remove providers registered with the Multi-Kernel Bridge.
- Added: kernel:add steps for in-process (micro-kernel skeleton, APP_SECRET file) and proxy mode
  (own Composer project, companion subscriber, PHP-FPM pool, signing key file).
- Added: Companion subscriber and standalone assertion check for proxy mode; the asserted user is
  signed in for the request with the instance's mapped roles.
