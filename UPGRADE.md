# Upgrade notes

Nothing is released yet; the first release of this branch will be `5.0.0.0`.

## Development builds (before the first release)

- The bridge now requires its profile package (`se7enxweb/exponential-platform-multi-kernel-profile-wordpress`);
  add its repository next to the bridge's until the first release.
- `johnpbloch/wordpress-core` 7.0 and later conflict with this branch (decision 11); WordPress 7
  is prepared on the `next` branch.
- `exponential:kernel:remove --purge` takes the bridge's data too (see `docs/install.md`).

## Moving to the next platform line

Require the next major of the bundle and of this bridge in the same Composer run, clear the cache
and run `exponential:kernel:doctor`; it reports an instance whose mode the new line would choose
differently, and how to change it.
