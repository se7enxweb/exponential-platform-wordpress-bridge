# Exponential Platform WordPress bridge

WordPress inside Exponential Platform: in-process on every line from DXP 2.5 to 6.x, or proxied. WordPress 6 and 7, signed sign-in from the platform, shared menus and search, wp-cli through exponential:kernel:run, cron through the platform, plugin installs only through Composer.

`se7enxweb/exponential-platform-wordpress-bridge` adds WordPress 6.x and 7.x to the Exponential Platform
Multi-Kernel Bridge (MKB, `se7enxweb/exponential-platform-multi-kernel-bundle`).

> **Status:** released as `1.0.0.0` (2026-12-21; later fixes count the last position, `1.0.0.1`); the
> branch head is on Packagist as `2.x-dev`. Branch `2.x`: DXP 2.5 (Synergy 3.4, PHP 7.4+, no Flex: register with `bin/mkb-install register <bundle class>`).

Install guide: [`docs/install.md`](docs/install.md). Upgrade notes: [`UPGRADE.md`](UPGRADE.md).

This package never requires WordPress. `exponential:kernel:add wordpress` installs WordPress core
with Composer, the bundle and this bridge, on the site that asks for it.

## Modes

**In-process** (MySQL/MariaDB platforms, first WordPress instance): WordPress runs inside the
platform's PHP process through `Kernel\WordPressKernel`:

- lazy boot, the way WP-CLI loads WordPress (constants, then `wp-settings.php`);
- every call runs inside the bundle's `StateGuard`, so the platform's superglobals, cwd, handlers,
  locale, timezone and output buffers are restored afterwards;
- `wp_redirect()` and `wp_die()` are turned into exceptions instead of `exit`, and the status,
  headers and cookies WordPress sends are captured into the platform response;
- WordPress's `shutdown` actions run inside the guard, WP-Cron is off (it runs from a timer);
- updaters and file edits are off (`DISALLOW_FILE_MODS`, `AUTOMATIC_UPDATER_DISABLED`);
- platform session and login cookies never reach WordPress;
- one main request per process: persistent workers (Velocity, FrankenPHP workers) use proxy mode.

**Proxy** (PostgreSQL and other platforms, a second WordPress instance, persistent workers): the
bundle's `ProxyKernel` talks FastCGI to WordPress's own PHP-FPM pool. The companion must-use plugin
`companion/mu-plugins/exp-mkb-companion.php` verifies the signed identity assertion (key, audience,
lifetime, request binding, replay) and logs the linked WordPress user in. Anything unsigned or
badly signed is ignored.

Companion settings (constants or environment, never literal secrets): `EXP_MKB_INSTANCE`,
`EXP_MKB_KEYS` (JSON, key id => base64 secret) or `EXP_MKB_KEYS_FILE` (a file holding that JSON,
readable only by the pool user; preferred, since PHP-FPM's `env[]` strips JSON quotes), `EXP_MKB_USERS` (`platform-master`, `two-way`,
`separate`), `EXP_MKB_LINK_BY_LOGIN`.

## kernel:add

`exponential:kernel:add wordpress` plans and applies (`Add\WordPressAddSteps`):

1. `composer require johnpbloch/wordpress-core --no-scripts`, restored if it fails;
2. the instance's own `wordpress/<name>/wp-content` with the companion in `mu-plugins`; the table
   prefix (`wp_<name>_` by default) is checked against the database first, and a clash refuses the add;
3. `var/multi-kernel/system/<name>/static-assets.conf`: Apache and nginx rules that serve only
   WordPress's static files (never its PHP);
4. proxy mode: the PHP-FPM pool, a front controller and `wp-config.php` without secrets, and the
   signing key file (`var/multi-kernel/secrets/<name>-keys.json`, 0640), referenced by the
   environment variable the command names.

Database credentials are references: `DATABASE_URL` parts for the same database, or
`EXP_MKB_<NAME>_DB_*` for a separate one.

A fatal error inside in-process WordPress ends with a plain error page and a log line, never half a
page.

## Configuration (in-process)

```yaml
exponential_multi_kernel:
    instances:
        blog:
            kernel: wordpress
            version: '6'
            mode: in-process
            root: '%kernel.project_dir%/wordpress'
            public_base_url: 'https://www.example.com/blog'
            identity: { mode: none }
            options:
                table_prefix: wp_blog_
                constants:
                    DB_NAME: '%env(EXP_MKB_BLOG_DB_NAME)%'
                    DB_USER: '%env(EXP_MKB_BLOG_DB_USER)%'
                    DB_PASSWORD: '%env(EXP_MKB_BLOG_DB_PASSWORD)%'
                    DB_HOST: '%env(EXP_MKB_BLOG_DB_HOST)%'
    routes:
        blog: { upstream: blog, path: /blog }
```

## Tests

```bash
vendor/bin/phpunit --testsuite unit
# against a real WordPress and its database:
MKB_WP_ROOT=... MKB_WP_DB_NAME=... MKB_WP_DB_USER=... MKB_WP_DB_PASSWORD=... MKB_WP_DB_HOST=... \
MKB_WP_TABLE_PREFIX=... MKB_WP_HOME=... vendor/bin/phpunit --testsuite integration
```

CI checks out the bundle and the profile from their public GitHub repositories.

## Code quality

PHPStan level 8 (`phpstan.neon.dist`) and the Symfony coding standard
(`.php-cs-fixer.dist.php`), both in CI next to the tests.

## License

GPL-2.0-or-later. See `LICENSE`.
