# Exponential Platform WordPress bridge

WordPress inside Exponential Platform: in-process on every line from DXP 2.5 to 6.x, or proxied. WordPress 6 and 7, signed sign-in from the platform, shared menus and search, wp-cli through exponential:kernel:run, cron through the platform, plugin installs only through Composer.

<!-- mkb-paths:start -->
## Which path are you on?

| You have today | You want | Your path |
|---|---|---|
| A running site (WordPress, Drupal, Joomla, Laravel, CodeIgniter, a Symfony app, Plone, a Python or Ruby app, any HTTP app, or an older Exponential site) | Exponential Platform in front of it now, its content in Exponential step by step, and in the end (optionally) pure Exponential without the MKB | **[Path A: migrate an existing site](#path-a-migrate-an-existing-site)** |
| Nothing yet (a new project) | A new Exponential Platform site with the MKB and one or more foreign kernels from day one | **[Path B: new site installation](#path-b-new-site-installation-into-the-mkb)** |
| An existing Exponential Platform project | Add a foreign kernel to it | Path B, from step 2 |

Path A has three stages; you may stop at any of them and stay there as long as you like:

```
Stage A1  run the existing site unchanged behind Exponential Platform (MKB bridge + profile)
   |          rollback: exponential:kernel:remove <name> --yes  (keeps every file and table)
Stage A2  import its content into Exponential in repeatable stages (SQLi Import: dry run, run, report, retry, undo)
   |          rollback per stage: ext:sqliimport:undo <run> ; route back with exponential:kernel:route:add
Stage A3  pure Exponential: remove the instance, the bridge and (optionally) the bundle; MKB no longer required
```

Full guides: [migrating an existing site](https://github.com/se7enxweb/exponential/blob/main/doc/eng-us/guides/platform-multi-kernel/migrating-an-existing-site.md) and [new site installation](https://github.com/se7enxweb/exponential/blob/main/doc/eng-us/guides/platform-multi-kernel/new-site-installation.md) (all pages: [kernel guide folder](https://github.com/se7enxweb/exponential/tree/main/doc/eng-us/guides/platform-multi-kernel), [doc.exponential.earth](https://doc.exponential.earth/platform/multi-kernel-bridge)).

This branch is for **DXP 2.5**: require `~1.0.0.0`.

## Path A: migrate an existing site

Mode for WordPress: in-process on every line on MySQL/MariaDB; proxied on another database, for a second instance and under persistent workers.

### Stage A1: run the existing WordPress site unchanged behind Exponential Platform

Before you start (manual): back up the site's files and database; note its address (PHP-FPM socket or HTTP address) and its document root.

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:~1.0.0.0
bin/mkb-install register --dry-run
bin/mkb-install register
bin/mkb-install config
composer require se7enxweb/exponential-platform-wordpress-bridge:~1.0.0.0   # also pulls its profile
bin/mkb-install register 'Exponential\MultiKernel\WordPress\ExponentialWordPressBridgeBundle'
bin/console exponential:kernel:doctor
bin/console exponential:kernel:add wordpress --name=blog --path=/blog --mode=proxy \
    --table-prefix=wp_ --set reconfigure=1 --no-composer --dry-run
```

`--table-prefix=<prefix> --set reconfigure=1` reuses the site's existing tables; a database of its own: `--db-mode=separate`. The plan lists packages, tables, routes, the pool and the environment variables to set; nothing changes. Then run the same command without `--dry-run`, with `--yes` (and `--apply-system` to install a generated PHP-FPM pool). Set the environment variables it prints, point the public host at the platform (manual), and check:

```bash
bin/console exponential:kernel:list
bin/console exponential:kernel:status
bin/console exponential:kernel:conformance blog
bin/console exponential:kernel:doctor
```

Rollback: `bin/console exponential:kernel:remove blog --yes` (registration only; files, tables and pool stay), then point DNS back (manual). Stage A1 is a supported end state.

### Stage A2: import the content into Exponential

**Precondition for Stage A2: an Exponential 6.0.15 installation with a siteaccess for the target site.** The MKB moves no content itself; content is imported by 7x SQLI Import (`se7enxweb/sqliimport` 2.0.8), whose commands run inside that installation's root against a siteaccess (`-s <siteaccess>`). In a platform project that is the bundled Exponential 6 kernel (`ezpublish_legacy/`, `se7enxweb/exponential:dev-main`, the 6.0.15 line) sharing the platform's database, with `expqueue` and `expui` active. Exponential Platform DXP ships no Exponential 6 kernel: use Exponential Platform Legacy (2.5, 3.3, 4.6, 5.0) or Nexus 1.2.0.x or earlier, or a plain Exponential 6.0.15 install on the same database. Expose the siteaccess first, then install the import tables (`./console ext:expqueue:install-schema`, `./console ext:sqliimport:install-schema`) and the `expqueue` cron line; the nine set-up steps are in the [migration guide](https://github.com/se7enxweb/exponential/blob/main/doc/eng-us/guides/platform-multi-kernel/migrating-an-existing-site.md).

Per section (news, blog, products ...), from the Exponential 6 root:

1. Create the import in the administration (Imports, Catalogue, New import) with the source `wxr`: the WordPress export file (Tools, Export): posts, pages, categories, tags, featured image, images in the content, custom fields. A WooCommerce shop: `woocommerce` (product CSV). Map it to a content class and parent node, with a key / remote ID pattern such as `wp-{id}` so re-runs update instead of duplicating. *(Manual: imports are defined in the admin editor.)*
2. Dry run, then run, then check:
   ```bash
   ./console ext:sqliimport:run <import> --dry-run --wait -s admin
   ./console ext:sqliimport:run <import> --wait -s admin
   ./console ext:sqliimport:status <run> -s admin
   ./console ext:sqliimport:report <run> --outcome=failed --output=var/import/run-<run>-failed.csv -s admin
   ./console ext:sqliimport:retry <run> --wait -s admin
   ```
3. Re-run (or schedule) the import while the old site is still edited; records are matched by key.
4. Switch that section to Exponential: `bin/console exponential:kernel:route:list`, `bin/console exponential:kernel:route:remove <route>`, then `bin/console exponential:kernel:route:match <url>`; purge with `bin/console exponential:kernel:cache:purge blog --tag=<tag>` and `php bin/php/ezcache.php --clear-id=content`. Changed URLs need redirects (manual).

Rollback of a stage: `./console ext:sqliimport:undo <run> --wait -s admin` (created objects go to the trash, updated ones get their previous version back) and `bin/console exponential:kernel:route:add <route> --upstream=blog --path=/blog`.

### Stage A3: pure Exponential, MKB no longer required

1. Last sync and freeze (manual): stop editing in the old site, run every import once more, check the reports.
2. Nothing may still route there: `bin/console exponential:kernel:route:list`; `bin/console exponential:kernel:remove blog --refuse-if-data` exits `2` while its directories or tables exist.
3. Remove the instance: `bin/console exponential:kernel:remove blog --dry-run`, then `--yes` (registration only, keeps the data) or `--purge --yes --confirm-name=blog --apply-system` (backed up first into `var/multi-kernel/backup/<time>-blog/`).
4. Remove the packages: `composer remove se7enxweb/exponential-platform-wordpress-bridge`, then `composer remove se7enxweb/exponential-platform-multi-kernel-bundle` when no instance is left (`bin/mkb-install unregister` first); move the MKB configuration file aside (manual).
5. Retire the old site's virtual host, pool and database server after your own backup (manual). The imported content stays: it is ordinary Exponential content.

## Path B: new site installation into the MKB

1. Create the project: Exponential Platform Legacy (`se7enxweb/exponential-platform-legacy`, with Exponential 6 and SQLi Import) or Exponential Platform DXP (`composer create-project se7enxweb/exponential-platform-dxp-skeleton exponential_website`, no Exponential 6 kernel); install it by its README.
2. Require the bundle and this bridge and check:
   ```bash
   composer require se7enxweb/exponential-platform-multi-kernel-bundle:~1.0.0.0
   bin/mkb-install register --dry-run
   bin/mkb-install register
   bin/mkb-install config
   composer require se7enxweb/exponential-platform-wordpress-bridge:~1.0.0.0   # also pulls its profile
   bin/mkb-install register 'Exponential\MultiKernel\WordPress\ExponentialWordPressBridgeBundle'
   bin/console exponential:kernel:doctor
   ```
3. Plan, then add the instance (the compatibility checker picks in-process or proxy; `--mode=proxy` forces proxy):
   ```bash
   bin/console exponential:kernel:add wordpress --path=/blog --dry-run
   bin/console exponential:kernel:add wordpress --path=/blog --yes
   ```
   Set the environment variables it prints; secrets stay references in `app/config/exponential_multi_kernel.yml`.
4. Check: `exponential:kernel:list`, `exponential:kernel:status`, `exponential:kernel:route:match <url>`, `exponential:kernel:conformance blog`, `exponential:kernel:doctor`.
5. Run the kernel's own tools and cron through the platform: `bin/console exponential:kernel:run blog -- <args>`.

Rollback: `bin/console exponential:kernel:remove blog --yes` (keeps data) or `--purge ...` (backed up first), then `composer remove se7enxweb/exponential-platform-wordpress-bridge`.

Platform guide: [wordpress.md](https://github.com/se7enxweb/exponential/blob/main/doc/eng-us/guides/platform-multi-kernel/wordpress.md).
<!-- mkb-paths:end -->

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
