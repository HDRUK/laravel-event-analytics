# Upgrading

## Versions

The package follows Semantic Versioning 2.0.0. Each release is a git tag `vX.Y.Z`, and a
published tag never changes.

| Version | What it can contain |
|---|---|
| **MAJOR** (`2.0.0`) | Breaking changes: a change to the rows written, a renamed or removed config key, event or public class, tighter rules on a shipped schema, a change to the HTTP contract, or a dropped PHP, Laravel or Spatie version. Its CHANGELOG entry has an **Upgrading: breaking changes** section |
| **MINOR** (`1.1.0`) | Additions only: new optional config keys, new default events and schemas, new commands or options, and opt-in behaviour that is off by default |
| **PATCH** (`1.0.1`) | Backward-compatible bug fixes. A security fix may tighten input validation in a PATCH; it is listed under **Security** in the CHANGELOG, with what input is now rejected |

Only the current MAJOR release is maintained. Support for an earlier MAJOR is decided when the
next one is planned (see [SECURITY.md](../../SECURITY.md)).

## Choosing a version constraint

Always require a tagged version, never `dev-main`.

```bash
# Recommended: any 1.x release from 1.0.0, never 2.0.0
composer require hdruk/laravel-event-analytics:^1.0

# PATCH releases only: any 1.0.x from 1.0.0, never 1.1.0
composer require hdruk/laravel-event-analytics:~1.0.0

# Pin an exact version, if your product must change only when you choose to
composer require hdruk/laravel-event-analytics:1.0.0
```

With `^1.0`, `composer update` brings in MINOR and PATCH releases; with `~1.0.0`, PATCH releases
only. A MAJOR release is only installed when you change the constraint.

Commit your product's `composer.lock`, so every environment installs the exact release you
tested, and an upgrade happens only when someone runs `composer update`.

## After upgrading

Package upgrades never change your published `config/event-analytics.php`. When a release changes
the package's copy, its `CHANGELOG.md` entry has an **Upgrading: config changes** section listing
the snippets to copy in by hand, and the stub's `config_version` goes up by one.

1. Copy in the changes listed under **Upgrading: config changes** for every release since yours.
2. Set `config_version` to the package's new value.
3. Run `php artisan event-analytics:list --validate`.

A `config_version` that differs from the package's never blocks tracking or writes to the log:
missing keys take the package defaults until you copy them in. `--validate` reports the mismatch:

- **Lower** than the package's: copy in the changes, then set the new value.
- **Higher** than the package's (for example after rolling back a release): remove the changes
  made for the newer release, then set `config_version` back to the package's value.

Keys the package doesn't know, such as ones removed in a newer release or added in one you rolled
back from, are ignored at runtime. `--validate` lists them, so you can remove them.

## Rolling back

To go back to an earlier release, require it exactly, then align your config:

```bash
composer require hdruk/laravel-event-analytics:1.0.0
php artisan event-analytics:list --validate
```

1. Remove the config changes you copied in for the newer releases, using their **Upgrading:
   config changes** sections.
2. Set `config_version` to the value of the release you rolled back to.
3. Run `php artisan event-analytics:list --validate` until it passes.

Rows already written stay in `activity_log`. If a newer release added a migration (such as a
column on the settings table), its CHANGELOG entry says whether to roll it back.
