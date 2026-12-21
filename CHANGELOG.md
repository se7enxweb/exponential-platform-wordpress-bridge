# Changelog

## Unreleased (next)

Prepared, not merged: wordpress 7 for when the owner widens decision 11 (with the bundle's
`extended_versions: [wordpress:7]` and the profile's `next` branch). Based on `6.x`.

- Updated: The core conflict allows wordpress 7; the profile requirement follows the profile's `next` branch (1.1).
- Added: kernel:remove steps for the instance's own database and a companion outside the project;
  PHPStan level 8 and the coding standard in CI; install guide (docs/install.md) and upgrade notes
  (UPGRADE.md).

## Unreleased (6.x)

Nothing is released yet. The first release of this branch will be `6.0.0.0`.

- Added: In-process WordPress kernel with lazy boot, state guard, redirect and wp_die capture,
  status, header and cookie capture, shutdown actions run inside, WP-Cron off.
- Added: Kernel factory registered with the Multi-Kernel Bridge.
- Added: Companion must-use plugin for proxy mode: verifies the signed identity and links the user.
- Added: Unit tests against a stand-in WordPress and integration tests against real WordPress 6.x.
- Added: kernel:add steps: Composer require without scripts and restored on failure, table prefix
  preflight, wp-content with the companion, static asset rules, and for proxy mode the PHP-FPM
  pool, front controller, wp-config.php and signing key file.
- Added: A fatal error inside in-process WordPress gives a plain error page and a log line.
- Updated: The companion reads its keys from EXP_MKB_KEYS_FILE as well.
- Updated: Requires the wordpress profile package
  (`se7enxweb/exponential-platform-multi-kernel-profile-wordpress`), whose version lifecycle
  kernel:add follows; it conflicts with johnpbloch/wordpress-core 7.0 and later, so an update cannot
  move the core past the versions decision 11 covers.
