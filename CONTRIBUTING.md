# Contributing

Thank you for helping. This package is shared by several products and its repository is
public, so every change follows the same bar: tests first, every local gate passing, and no
internal details in the code or docs.

## Development set-up

You need PHP 8.3 or later with `ext-intl` and `pdo_sqlite`, and Composer. For the coverage report
and mutation testing you also need Xdebug or PCOV.

```bash
composer update
composer check
```

This repository doesn't commit a `composer.lock`: the package is tested across a matrix of PHP
and Laravel versions, so dependencies are resolved fresh for each job.

Tests use Orchestra Testbench with an in-memory SQLite database. Don't point the tests at any
other database. `phpunit.xml.dist` sets the database, cache, session and queue the tests rely on,
so they don't depend on the Testbench skeleton's `.env` (see below).

### Trying the commands locally

This repository is a package, so it has no `artisan` file. Testbench's runner,
`vendor/bin/testbench`, boots a skeleton Laravel application from `vendor/` and loads the
package's service provider (listed in `testbench.yaml`), so the commands can be tried without
installing the package in a product first:

```bash
vendor/bin/testbench vendor:publish --tag=event-analytics-config
vendor/bin/testbench event-analytics:list --validate
vendor/bin/testbench event-analytics:list
vendor/bin/testbench event-analytics:export --pretty
```

- Where a message says `php artisan`, use `vendor/bin/testbench` instead.
- The config is published into the skeleton under `vendor/`. Edit it there to try changes; a
  `composer install` or `composer update` replaces the skeleton, so publish again afterwards.
- On its first run, the runner creates the skeleton's `.env` from its `.env.example`. That is the
  environment the runner uses, not the tests'. The tests also ignore a config published into the
  skeleton: each one starts unpublished and publishes what it needs.
- `list` and `export` need no database with the default settings driver. `toggle` needs a writable
  settings repository (`DatabaseEventSettingsRepository`) and a database with its table: point
  the skeleton at a local database of your own for that, never a shared or production one.

## Composer scripts

| Script | What it does |
|---|---|
| `composer lint` | Checks code style with Laravel Pint (`pint.json`, preset `laravel`). Run `vendor/bin/pint` to fix |
| `composer analyse` | Larastan (PHPStan) at level 8 over `src/`, with no baseline |
| `composer test` | The test suite, without the `performance` group |
| `composer test:performance` | Only the `performance` group, with Xdebug off |
| `composer test:coverage` | The suite with a coverage report in `build/coverage` (reported, not enforced) |
| `composer mutate` | Infection over `src/Security` and `src/Rules`, with a minimum covered MSI of 95% |
| `composer urls` | The URL report: every URL, `www.` hostname and email address in the repository |
| `composer check` | `lint`, `analyse`, `test`, `test:performance`, `mutate`, `composer validate --strict` and `composer audit`, stopping at the first failure |

**All of them must pass before you open a pull request.** `composer check` runs them in one go;
add the `composer urls` output to the PR description.

An optional pre-push hook runs `composer check` for you:

```bash
git config core.hooksPath .githooks
```

Hooks can be skipped, so the PR template asks you to confirm that `composer check` passed.

See [docs/CONVENTIONS/testing.md](docs/CONVENTIONS/testing.md) for how to write tests.

## Code style

Beyond what Pint enforces:

- **Precise types.** Docblock types record what the code guarantees: for example,
  `non-empty-lowercase-string` for an event key and `positive-int` for a size limit. Larastan
  (level 8, run by `composer check` and CI) holds every caller to them, so code can rely on
  validated values without checking them again. Keep to the existing types, and type new code as
  precisely as it can actually guarantee. Where a raw value enters (config, request input), narrow
  it with a real check; never override a type with `@var` or `assert()`. Level 8 doesn't check
  `mixed` values against these types, which is why the check belongs at that boundary.

## Pull requests

- Write the failure and regression tests first, then the happy path, then the code.
- Fill in the PR template, including its change checklist: every change to an event, schema,
  default or behaviour needs tests, a version classification, docs, and the reporting update
  requests described in `docs/CONVENTIONS/requesting-reporting-updates.md`.
- Paste the `composer urls` output into the description. A developer reviews it. The only real
  URLs allowed in the repository are:
  - the package's own public repository URL, in `docs/` and `README.md`;
  - the W3C XML Schema instance namespace in `phpunit.xml.dist`;
  - the Keep a Changelog and Semantic Versioning links in the `CHANGELOG.md` header.

  Everything else uses placeholders such as `https://example.org` and `user@example.com`. Never
  add secrets, real hostnames, internal links, ticket references, env values or personal data.

## Continuous integration

GitHub Actions (`.github/workflows/ci.yml`) runs Pint, Larastan, the test suite on PHP 8.3 and
8.4 with Laravel 12 and 13, a `--prefer-lowest` job, Infection, `composer validate --strict`,
`composer audit` and a secret scan. It also publishes a coverage report. The `performance` group
runs only locally, because timings on shared CI runners are unreliable.

**CI is checked by a developer.** A developer confirms that CI is green once when the remote
repository is first set up, then on every pull request before it is merged, and on the commit
that is tagged for a release. Every CI job except the coverage report is a required status check
on `main`.

## Changing the config

The config's shape is defined in a few places that must change together. To add, change or remove
a key:

1. **The stub**, `config/event-analytics.php`: the key, its default and a comment explaining it.
2. **The default**, `src/Config/ConfigDefaults.php`: the value a project gets when the key is
   missing. A test fails if it doesn't match the stub.
3. **The validation rule**, in `src/Config/ConfigRules.php`: `rules()` for top-level keys,
   `routeRules()` for the route keys, and `eventRules()` for per-event keys. Reuse the existing
   rule helpers (`boolean()`, `integer()`, `string()`, `implementing()` and so on) where one fits.
   A key checked against a regular expression gets its pattern in the `PATTERNS` constant, ending
   in `$/D`, and uses `pattern('<name>', …)`. The `subjects` and `subject_types` rules are in
   `SubjectRules`, and the checks on each event's schema in `SchemaRules`. `ConfigValidator`
   walks the config with these rules; it changes only if the walk itself does.
4. **The message**, `src/Config/ConfigMessages.php`, only if no existing message fits. Messages
   name the key and what it must be, never the value.
5. **The coverage entry**, `tests/Feature/Config/ConfigCoverageTest.php`: the tests that prove
   the key changes behaviour (see `docs/CONVENTIONS/testing.md`).
6. **The docs**, `docs/SETUP/configuration.md`, if the key adds a new kind of rule.

Any change to the stub also needs a new config version: raise `config_version` in the stub and
`ConfigValidator::CONFIG_VERSION` together (a test fails when they differ), and add an
"Upgrading: config changes" section to the CHANGELOG entry.

## Versioning and releases

The package follows Semantic Versioning 2.0.0, released as annotated git tags
`vX.Y.Z`. Projects pin a version constraint, so they can stay on, or roll back to, an earlier
release.

1. **Decide the version number.**
   - MAJOR for anything breaking: a change to the rows written, renaming or removing a config
     key or changing its meaning, tightening a shipped schema's rules, renaming or removing a
     shipped schema or event, any change to the HTTP contract, renaming or removing a public
     class, method, contract, facade method, command or option, or dropping a supported PHP,
     Laravel or Spatie version.
   - MINOR for additions only: new optional config keys, new events or schemas in the stub, new
     commands or options, new contracts with default implementations, and opt-in behaviour that
     is off by default.
   - PATCH for backward-compatible bug fixes. A security fix may tighten validation in a PATCH,
     listed under **Security**.
2. **Write the CHANGELOG entry**, including "Upgrading: config changes" when the config stub
   changed (and raise `config_version` in the stub and `ConfigValidator::CONFIG_VERSION`), and
   "Upgrading: breaking changes" for a MAJOR.
3. **Check CI is green** on the commit to be released.
4. **Tag it**: an annotated tag `vX.Y.Z` on `main`. Pre-releases use tags such as
   `v2.0.0-beta.1`.

Published tags are never moved, deleted or re-pointed. A bad release is fixed by releasing a new
version.

## Recording AI tool use

`AI_TRANSPARENCY.md` records every AI model and tool used on this repository. If you use an AI
tool that doesn't update the file itself, add or extend its row by hand: model, model ID, tool,
first and last dates used (YYYY-MM-DD), what it was used for, and the build steps it worked on.
Only add or extend rows; never delete or rewrite one, and never record names, emails or account
details.
