# Installing the WordPress bridge

> Unreleased: not on Packagist yet. Until the first release the packages install from their public
> GitHub repositories as Composer VCS repositories; the bundle's `docs/install.md` lists them.

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:^2.0
composer require se7enxweb/exponential-platform-wordpress-bridge:^2.0   # also its profile
bin/console exponential:kernel:doctor
```

The bridge's major follows the bundle's (one per platform line). It requires its profile package,
`se7enxweb/exponential-platform-multi-kernel-profile-wordpress`, whose version lifecycle
`kernel:add` follows, and never WordPress itself: `kernel:add` installs WordPress for the site that asks.

```bash
bin/console exponential:kernel:add wordpress --path=/blog --dry-run
bin/console exponential:kernel:add wordpress --path=/blog --yes
```

The plan names the environment variables to set (database credentials, signing key file); no
secret is written into the configuration. `bin/console exponential:kernel:add --help` lists the
options; bridge settings go through `--set key=value`.

## Removing an instance

```bash
bin/console exponential:kernel:remove <name> --yes                                  # registration only
bin/console exponential:kernel:remove <name> --purge --yes --confirm-name=<name>     # data too, backed up first
```

With `--db-mode=separate` its tables (the instance's prefix) in its own database are dumped into the backup, then dropped; in the platform's database the bundle does it. The companion plugin moves into the backup when the content directory is outside the project.
