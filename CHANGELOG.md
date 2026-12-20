# Changelog

## Unreleased (6.x)

Nothing is released yet. The first release of this branch will be `6.0.0.0`.

- Added: In-process WordPress kernel with lazy boot, state guard, redirect and wp_die capture,
  status, header and cookie capture, shutdown actions run inside, WP-Cron off.
- Added: Kernel factory registered with the Multi-Kernel Bridge.
- Added: Companion must-use plugin for proxy mode: verifies the signed identity and links the user.
- Added: Unit tests against a stand-in WordPress and integration tests against real WordPress 6.x.
