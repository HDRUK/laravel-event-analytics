# Testing

Tests are judged by what they prove, not by how much code they cover.

## Test first

For every change, write the tests in this order, then the code:

1. **Failure and regression tests**: what must be rejected, what must never happen, and the bug
   being fixed.
2. **Happy-path tests**: what the change makes work.

Run them before writing the code and check that they fail for the right reason.

## Style

- PHPUnit **class-style** tests, one class per file, with `test_snake_case` method names.
- Test classes are split into two sections, in this order: failure and regression tests, then
  happy-path tests. Related tests can therefore sit in different sections.
- A test value used more than once (set up in one place and asserted in another, or shared by
  several tests) is a class constant, and both the setup and the assertion use it. Values shared
  across test classes, such as `STUB_EVENT`, live in `Tests\TestCase`. Prefer scalar constants,
  so scenarios can combine them. Two kinds of value stay literal:
  - **Values the code computes**, such as a route URI joined from a prefix and a path: building
    the expected value from the constants would repeat the logic under test.
  - **Message text**, so a change of wording shows up in the test diff. An identifier inside a
    message, such as an event key, can still come from a constant.
- No Pest, and no doc-comment annotations: use PHPUnit attributes such as `#[Group]` and
  `#[DataProvider]`.
- Feature tests extend `Hdruk\EventAnalytics\Tests\TestCase`, which boots the package in
  Orchestra Testbench. Tests that need no Laravel application extend PHPUnit's `TestCase`.
- A hardened rule's test extends `Tests\Unit\Rules\HardenedRuleTestCase`, which runs the tests
  every rule shares: the rule and its exported pattern reject and accept the same values,
  non-strings, invalid UTF-8 and over-long values are rejected, and the export carries the
  rule's limits. The rule's test supplies the rule, its expected maximum and pattern, a valid
  value of any length, and the values the pattern rejects and accepts. Tests only that rule
  needs, such as `SafeUrl`'s server-only checks, stay in its own test.
- The only database is Testbench's in-memory SQLite. Never connect a test to any other database.
- Test data uses clearly fictional placeholders, such as `user@example.com` and
  `https://example.org`.

## The test suites

| Command | What runs |
|---|---|
| `composer test` | `tests/Unit` and `tests/Feature`, without the `performance` group |
| `composer test:performance` | Only the `performance` group, with Xdebug off |
| `composer test:coverage` | The suite with a coverage report in `build/coverage` |
| `composer mutate` | Infection over `src/Security`, `src/Rules`, `src/Export`, `src/Config`, `src/Registry`, `src/Schemas`, `src/Tracking`, `src/Writing`, `src/Jobs` and `src/Auth` |

### The `performance` group

Tests in the `performance` group (`#[Group('performance')]`) enforce the middleware performance
budgets. They run only locally, through `composer check`, and never in CI, because timings on
shared CI runners are unreliable. They are also left out of the coverage and Infection runs,
because Xdebug, PCOV and mutation testing slow the code down and would make the timings
meaningless.

The budgets are fixed values held in the test constants. Only a developer changes a budget. If
a budget test keeps failing, don't raise the budget: find the cost or ask a maintainer.

CI still runs the structural tests that keep middleware work after the response, which don't
depend on timings.

### Coverage

Coverage is **reported, not enforced**: there is no minimum. A test written only to raise the
number should be rejected in review.

### Mutation testing

Infection mutates the code that decides what input and what config are accepted, and requires a
minimum covered MSI of 95%:

- the input sanitiser (`src/Security`) and the hardened rule classes (`src/Rules`): the
  package's defences against untrusted front-end input;
- the schema export (`src/Export`), which decides what front-ends accept;
- config validation (`src/Config`), which decides whether a config is valid, and so whether
  anything is tracked;
- the event registry (`src/Registry`), which decides which events a route tracks;
- the schemas (`src/Schemas`), whose rules decide what each default event stores;
- the tracker (`src/Tracking`), which decides in what order the switches and checks run, and
  how each failure ends;
- the writer (`src/Writing`), which sets every column of a row;
- the queue job (`src/Jobs`), which decides when a failed write is retried and when it is reported;
- the default user resolver (`src/Auth`), which decides whose guard is read.

Declarations and wiring (enums, contracts, exceptions, the facade and the service provider) are
left out: their mutants mostly can't change behaviour, and integration tests cover them. Add a
folder when its code makes decisions and a trial run finds real gaps.

A test that runs this code without checking its behaviour is a real risk. Mutation testing finds
such tests; line coverage doesn't.

A surviving mutant gets a test, unless it can't change behaviour (a cast PHP makes anyway, say).
Then it gets an entry in `infection.json5` that matches its exact line, with a comment giving the
reason, so no other mutant on that line or elsewhere is hidden.
Infection writes its temporary files to the system temp folder (`<temp>/infection`, shared by
every project on the machine that uses Infection's default) and its logs to `build/infection`.
After a run that finishes, Infection deletes its temporary files except PHPUnit's result caches
(test names, results and timings), which it keeps so later runs can start with the tests that
failed last; it deletes caches older than 30 days. A run with `--debug`, or one that stops early,
leaves everything in place. The config sets no `tmpDir` because Infection splits its options at
spaces, so a temp folder whose path contains a space (such as one inside a repository cloned under
a folder name with a space) breaks the run.

### Tracking tests

Tests that write rows extend `Tests\Feature\Tracking\TrackingTestCase`. It runs Spatie's own
migrations and creates tables for the fixture models (`Fixtures\User`, `Fixtures\Dataset`,
`Fixtures\Enquiry`) in the in-memory database, and its `publishWith()` publishes the stub with
some keys changed. Event fields are changed through its second argument, because an event
key's `.` can't be part of a dot-notation path.

- **Every entry point behaves the same.** `EntryPointsTest` runs each step of the tracker's
  flow (config, switches, event, properties, subject, drivers, write, causer) through every
  entry point: `track()`, `custom()` and the five verbs, using a data provider. An entry point
  that stops following the shared flow fails on its own row. A new entry point is added to its
  provider, and a new step to the flow gets a test there. The steps' details are tested once,
  through one entry point, in the other tracking tests.
- **Row-format tests are regression guards.** `RowFormatTest` asserts every `activity_log`
  column for each default event: the row format is what reports depend on, so any change to it
  shows up as a failing test. A new default event gets a row-format test.
- **Write errors** are caused by dropping the `activity_log` table. `ActivityWriter` is `final`
  and isn't mocked.
- **Values in errors.** Tests of a failure pass a sentinel value and assert that it appears in no
  result, message or report.
- **Octane.** `OctaneSandboxTest` builds the tracker, then makes a copy of the application the
  current container, as Octane does for each request, and checks that the copy's bindings are
  used. A long-lived class that resolves per-request objects gets a test like it.

### No raw SQL

`tests/Unit/NoRawSqlTest.php` fails if any file in `src/` calls `DB::raw` or a `whereRaw` variant.
Every write goes through Spatie and Eloquent with bound parameters.

### Config coverage

`tests/Feature/Config/ConfigCoverageTest.php` lists every config key, including each per-event
key as `events.*.<field>`, with the tests that prove changing it changes behaviour. It fails when:

- a key in `config/event-analytics.php` has no entry, or an entry names no key;
- an entry names a test method that doesn't exist.
- the stub's reference event entry and `EventDefinition`'s public properties (in snake_case,
  except `key`, `logName` and `event`, which come from the event key) list different fields.

While the package is being built, an entry may be `'pending'`. Once the build is complete,
`PENDING_ALLOWED` is set to `false` and a pending entry fails. A new config key therefore needs
its tests in the same change.

`ConfigDefaultsTest` checks that `ConfigDefaults` (the values a missing key takes) matches the
stub, so the two can't drift apart.

### Default schema tests

Each schema in `src/Schemas` has its own test, `tests/Feature/Schemas/<Schema>Test.php`. A
schema with rules extends `DefaultSchemaTestCase`, which runs the shared tests: each invalid
payload is rejected on its key, each valid payload is kept as sent, and the rules are within the
exportable rule subset. The schema's test supplies the schema and both lists of payloads, which
can't be empty, and adds any tests only it needs. `EmptySchema`, with no rules, has a plain test.

`DefaultSchemaCoverageTest` fails when:

- a concrete `Schema` class in `src/Schemas` has no `<Schema>Test`;
- a schema with rules has a test that doesn't extend `DefaultSchemaTestCase`;
- the stub's events don't use exactly the package's schemas.

So a new default schema, or a stub event with a different schema, needs its test file in the
same change.
