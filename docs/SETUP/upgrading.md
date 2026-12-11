# Upgrading

Package upgrades never change your published `config/event-analytics.php`. When a release changes
the package's copy, its `CHANGELOG.md` entry has an **Upgrading: config changes** section listing
the snippets to copy in by hand, and the stub's `config_version` goes up by one.

After upgrading:

1. Copy in the changes listed under **Upgrading: config changes** for every release since yours.
2. Set `config_version` to the package's new value.
3. Run `php artisan event-analytics:list --validate`.

A `config_version` that differs from the package's never blocks tracking or writes to the log:
missing keys take the package defaults until you copy them in. `--validate` reports the mismatch:

- **Lower** than the package's: copy in the changes, then set the new value.
- **Higher** than the package's (for example after rolling back a release): remove the changes
  made for the newer release, then set `config_version` back to the package's value.
