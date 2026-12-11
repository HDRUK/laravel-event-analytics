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
