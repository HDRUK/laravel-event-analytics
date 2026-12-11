# Artisan commands

The package has three commands. Each checks the published config with the same validator
tracking uses, and never writes to the log.

- `list --validate` lists every problem and notice it finds (see
  [`event-analytics:list`](#event-analyticslist)).
- Every other command checks the config first and exits `1` if it can't be used, with the same
  one-line message tracking throws: for an unpublished config, the `vendor:publish` command to
  run; for an invalid one, the first problem, how many more there are, and a pointer to
  `list --validate`.

No command prints the schema token, connection details, other config values or environment
values. Problems name the key and the expected type, never the value; a settings driver or
tracking gate error names only the error's class, because its message can hold SQL or connection
details.

The commands aren't restricted to particular users or roles: see
[security](../CONVENTIONS/security.md#the-artisan-commands).

| Command | Does |
|---|---|
| [`event-analytics:list`](#event-analyticslist) | Lists the registered events, or checks the whole config with `--validate` |
| [`event-analytics:toggle`](#event-analyticstoggle) | Enables or disables an event, or its causer, in the settings repository |
| [`event-analytics:export`](#event-analyticsexport) | Prints or writes the interaction events' JSON Schemas |

## `event-analytics:list`

```bash
php artisan event-analytics:list
php artisan event-analytics:list --validate
```

Without options, it prints a table of every registered event, in config order:

| Column | Shows |
|---|---|
| Event | The key, `log_name.event` |
| Channel | `interaction` or `server` |
| Schema | The schema class |
| Enabled | `yes` or `no`, and where it comes from: `(override)` from the settings repository, or `(registry)` from the config |
| Track causer | The same, for `track_causer` |
| Write mode | `sync`, `defer` or `queue`, and where it comes from: `(event)` from the event's own `write_mode`, `(global)` from the global `write_mode`, or `(default)` when the global key is missing and the package default is used |
| Routes | The event's `routes` patterns, or `-` |

Above the table, it prints the global switches as the `TrackingGate` in `global.driver` gives
them at that moment, with the gate's class, for example:

```text
Global switches (Hdruk\EventAnalytics\Gates\PennantTrackingGate): tracking on, attribution off.
```

When Spatie's logging is switched off in the config (`activitylog.enabled` is `false`), a
warning says so, as no event is written then.

An invalid config exits `1`, pointing to `--validate`. A tracking gate or settings driver error
exits `1`, naming the error's class.

| Option | Effect |
|---|---|
| `--validate` | Checks the whole config and lists every finding instead of the table. **Problems** stop tracking until they are fixed: an unpublished config, or any rule the config breaks (see [validation](configuration.md#validation)). **Notices** don't: a missing key, an unknown key (naming its event, for a key in an event entry) and a `config_version` different from the package's. Exits `0` with "The event-analytics config is valid." when there are none, and `1` otherwise, notices included. |

Run `list --validate` in CI or on deploy, and after every upgrade (see
[upgrading](upgrading.md)): an invalid config switches the package's routes off and stops all
tracking, and a notice usually means a config change from a release hasn't been copied in.

### Before relying on the table

The table shows each event's own settings, **not whether rows are being written**. Before
relying on it, check what it leaves out:

- **The global switches win over every column.** They are printed above the table, not
  combined into it: with tracking off, no event writes a row, whatever its Enabled column says;
  with attribution off, no row stores a causer, whatever its Track causer column says (see
  [the global switches](configuration.md#the-global-switches-globaldriver)). Spatie's own
  logging switch stops every event the same way; the command shows `activitylog.enabled`, but
  not `activity()->disableLogging()`, which code calls at run time, often in seeders and
  imports.
- **Each call is still checked.** An enabled event is only written when its properties pass
  the schema; from the tracking endpoint, when the caller also passes the event's
  `requires_auth` and `ability`; and from the middleware, when the response is successful. A
  causer is only stored when the call passes one or a user is signed in.
- **The values are as they were when the command ran.** The settings repository's overrides
  are included (with `DatabaseEventSettingsRepository`, the rows in its table, read through
  its cache), but they can change at any time with `toggle`. A config change only reaches
  running processes once they restart.

See [switch precedence](../ARCHITECTURE/overview.md#switch-precedence) for the full order.

## `event-analytics:toggle`

```bash
php artisan event-analytics:toggle pages.viewed --disable
php artisan event-analytics:toggle pages.viewed --enable --causer=off
php artisan event-analytics:toggle pages.viewed --reset
```

Sets or clears an event's overrides in the settings repository, then prints the event's
`enabled` and `track_causer` before and after, each with its source. The change applies from the
next tracked call: the repository clears its cached read of the event (see
[per-event overrides](configuration.md#per-event-overrides-settingsdriver)).

| Argument or option | Effect |
|---|---|
| `event` | The event's key. Required; an unregistered key exits `1`. |
| `--enable` | Overrides `enabled` to on. |
| `--disable` | Overrides `enabled` to off. |
| `--causer=on\|off` | Overrides `track_causer`. |
| `--reset` | Clears both overrides, so the config's values apply again. |

An option that isn't given keeps the event's current override: `--causer=off` alone leaves an
`enabled` override as it is. It exits `1`, changing nothing, when:

- no option is given;
- `--enable` and `--disable` are given together;
- `--reset` is given with any other option;
- `--causer` is neither `on` nor `off`;
- the config is invalid, or the event isn't registered;
- the settings repository is read-only. The default, `ConfigEventSettingsRepository`, is: switch
  `settings.driver` to `DatabaseEventSettingsRepository` (or your own writable repository), or
  change the event in the config instead;
- the settings driver fails, naming the error's class.

## `event-analytics:export`

```bash
php artisan event-analytics:export
php artisan event-analytics:export --pretty
php artisan event-analytics:export resources/tracking/schemas.json
```

Prints the interaction events that may be sent over HTTP, with their JSON Schemas: exactly the
body the [schema route](../ARCHITECTURE/overview.md#the-schema-route) answers with, encoded the
same way. An event disabled in the config or by an override is left out, as it is from the
route. Unlike the route, the command ignores the global tracking switch, so the schemas can be
exported, for example at build time, while tracking is off.

| Argument or option | Effect |
|---|---|
| `path` | Writes the JSON to this file instead of printing it, and prints how many events it exported. A path it can't write, such as one in a missing directory, exits `1`. |
| `--pretty` | Indents the JSON. The `version` is the same either way: it is a hash of the events, not of the output. |

It exits `1` for an invalid config, an unwritable path or a settings driver error.
