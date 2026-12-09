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
- The only database is Testbench's in-memory SQLite. Never connect a test to any other database.
- Test data uses clearly fictional placeholders, such as `user@example.com` and
  `https://example.org`.

## The test suites

| Command | What runs |
|---|---|
| `composer test` | `tests/Unit` and `tests/Feature`, without the `performance` group |
| `composer test:performance` | Only the `performance` group, with Xdebug off |
| `composer test:coverage` | The suite with a coverage report in `build/coverage` |
| `composer mutate` | Infection over `src/Security` and `src/Rules` |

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

Infection mutates the security code (the input sanitiser in `src/Security` and the hardened rule
classes in `src/Rules`) and requires a minimum covered MSI of 90%. These classes are the
package's defences against untrusted front-end input, so a test that runs them without checking
their behaviour is a real risk. Mutation testing finds such tests; line coverage doesn't.
Until those directories contain code, `composer mutate` reports that it is not applicable.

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
