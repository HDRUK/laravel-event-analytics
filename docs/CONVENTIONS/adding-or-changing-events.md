# Adding or changing events

## Naming

An event key is `log_name.event`: two parts of 1 to 64 lowercase letters, digits or `_`, in
snake_case, with a plural `log_name` (`datasets.viewed`, `searches.filtered`).

## Writing a schema

A schema extends `Hdruk\EventAnalytics\Schemas\Schema` and returns Laravel validation rules from
`rules()`, keyed by property name:

```php
use Hdruk\EventAnalytics\Rules\Identifier;
use Hdruk\EventAnalytics\Rules\SafePath;
use Hdruk\EventAnalytics\Schemas\Schema;

final class ReportDownloadedSchema extends Schema
{
    public function rules(): array
    {
        return [
            'report' => ['required', new Identifier],
            'source_path' => ['required', new SafePath],
        ];
    }
}
```

- **`rules()` runs during config validation**, so building the rules must have no side effects
  and must not query the database. This is enforced: a `rules()` that queries is a config
  problem, on any event (see [why](#why-rules-must-not-query)). A rule that queries when it
  *validates*, such as `exists:`, is different: it is allowed on a `server` schema only, and adds a
  query to every tracked call of that event.
- **Only validated keys are stored.** Properties without a rule are dropped before the size check,
  so they never count towards `max_properties_bytes`. The size is measured as stored: the
  JSON-encoded properties, where a non-ASCII character such as `é` takes six bytes (`é`).
- **Store identifiers, not free text.** A form's identifier, never its field values; the filter
  keys, never the search terms. If free text is unavoidable, use `new SafeText(max)` and get a
  privacy review: free text can carry personal data.
- **Use the hardened rule classes** for strings from the front-end or from request data, never
  plain `string` or `url`. See [security](security.md) for which to use, and for writing your
  own rule class when none of them fits.
- **Empty strings skip rules that aren't required.** Laravel doesn't run a rule such as
  `new Identifier` on an empty string unless the attribute is `required`. Add `required` to list
  items too (`'filter_keys.*' => ['required', new Identifier]`), or an empty item is stored.

### Why `rules()` must not query

Building the rules is not the same as checking a value with them. `exists:datasets,id` builds
without a query and queries only when a value is checked. `Rule::in(Dataset::pluck('slug'))`
queries while the rules are built, and is a config problem.

- **Validity must not depend on data.** The config is validated on first use. If building the
  rules queried, whether the config is valid, and so whether anything is tracked, could change
  with the contents of the database, and differ between environments with the same config.
- **Validation must work without a database.** `event-analytics:list --validate` and the first
  use of the package must not need one: for example in CI, before migrations have run, or where
  the database is down. A query there would fail, or pass by luck.
- **The exported schema must be stable.** An interaction schema is exported for the front-end
  and given a version hash. Rules built from data would change the export, and its version,
  whenever the data changed, without any change to the code.
- **No hidden cost.** The rules are built for every tracked call too, so a query in `rules()`
  would be an extra query on every call, in the caller's process.

The config validator counts the database queries each schema's `rules()` makes, through
Laravel's `QueryExecuted` event, and reports any as a problem naming the event. It can't stop the
query (it has run once by then), and it sees only queries through Laravel's database
connections: other side effects, such as HTTP calls or writing to the cache, stay a convention.
Without the check the rule would be a convention only, so don't remove it without changing this
decision. If a list of values must come from data, put it in an enum instead (see
[Value lists](#value-lists-the-referrallinkschema-pattern)).

### Interaction schemas: the exportable rule subset

The schema of an `interaction` event is exported as JSON Schema for the front-end, so it may use
only rules that convert. Any other rule makes the config invalid: the problem names the event, the
property, the rule and the reason. `server` schemas may use any Laravel rule.

| Laravel rule | JSON Schema |
|---|---|
| `required` | listed in `required` |
| `nullable` | `type: [T, "null"]` |
| `string` / `integer` / `boolean` | `type` |
| `uuid` | `type: string`, `format: uuid` |
| `list`, with `field.*` rules | `type: array`, with `items` from the `field.*` rules |
| `max:n` / `min:n`, on a `string`, `integer` or `list` | `maxLength`/`minLength`, `maximum`/`minimum`, `maxItems`/`minItems` |
| `Rule::enum(BackedEnum::class)` | `enum` of all the backing values (`only()` and `except()` aren't allowed) |
| `SafePath` / `SafeUrl` / `Identifier` / `SafeText`, or your own `HardenedRule` | `type: string` with the rule's `maxLength` and `pattern` |

The schema as a whole is `type: object` with `additionalProperties: false`.

- **Properties are flat.** A property is a top-level name, or `name.*` for the values of a list.
  Objects, and lists of lists or of objects, aren't allowed: reports query flat keys easily, and
  a flat schema is simple to check and export.
- **Each property needs exactly one type rule:** `string`, `integer`, `boolean`, `list`, `uuid`,
  `Rule::enum`, or a rule class. Without one, a property built from other rules alone could hold
  an array or an object. A list's values (`field.*`) need their own type rule too.
- **`max` and `min` appear at most once each**, with a whole number, and only on a `string`,
  `integer` or `list`. A rule class or `Rule::enum` already sets its own limits.
- **Not allowed, with the reason and what to use instead:**
  - plain `url`: it accepts `javascript:` and `data:` URLs. Use `SafeUrl`.
  - `array`, and named keys (`a.b`): objects are outside the subset. Use flat properties, or
    `list` with `field.*` rules.
  - a `list` without `field.*` rules: everything under it would be stored unchecked.
  - values (`a.*`) without a `list` rule on `a`: the parent has no type to export.
  - `numeric`: decimal numbers are rarely needed for analytics properties. Use `integer`, in a
    smaller unit if needed (milliseconds rather than seconds). If the value must be a decimal, use
    a [rule class](security.md#your-own-rule-class) with a decimal pattern, such as
    `^-?\d+(\.\d+)?$`; it is stored as text. Not plain `string`, which accepts any text.
  - `in:` and `Rule::in`: use `Rule::enum` (see [Value lists](#value-lists-the-referrallinkschema-pattern)).
  - `regex:`: write a rule class instead (see [your own rule class](security.md#your-own-rule-class)),
    which exports the pattern it enforces and is tested like the package's own.
  - rules that query the database, such as `exists:`: over HTTP they would let a caller probe
    which records exist.
  - closures and other rule objects: they can't be expressed in JSON Schema.
- **The server stays the authority.** The exported schema helps the front-end reject bad input
  early, but checks a JSON Schema can't express, such as `SafeUrl`'s username check, run only on
  the server.

Rules are read as Laravel reads them, so `'required|string|max:64'` and
`['required', 'string', 'max:64']` are the same.

### Value lists: the `ReferralLinkSchema` pattern

A list of values used by one event lives in a string-backed enum in the product's own code, and
the schema validates it with `Rule::enum(...)`, which exports all the enum's backing values. The
schema reads the enum from one small protected method, so a product changes the list by overriding
that method in a subclass.

**Why an enum, not a database table:** the list is part of the code, so building the rules never
needs a database (see [why `rules()` must not query](#why-rules-must-not-query)). The package
can't read value lists from a database anyway, because it knows nothing about a product's tables,
and products should follow the same pattern for their own lists: config validation, the exported
schema and its version then stay the same whatever the data. A new value is a code change,
reviewed and released like any other.

For example:

```php
// app/Enums/ProductDestination.php
enum ProductDestination: string
{
    case Portal = 'portal';
}

// app/Tracking/Schemas/ProductReferralLinkSchema.php
final class ProductReferralLinkSchema extends \Hdruk\EventAnalytics\Schemas\ReferralLinkSchema
{
    protected function destinations(): string
    {
        return ProductDestination::class;
    }
}
```

Then point the event's `schema` at the subclass in the published config:

```php
'clicks.clicked_referral_link' => [
    'schema' => \App\Tracking\Schemas\ProductReferralLinkSchema::class,
    'channel' => Channel::Interaction,
],
```

The default schemas aren't `final`, so a subclass can also override `rules()` or `messages()`. A
subclass that overrides `rules()` no longer picks up changes to the parent's rules on upgrade, so
override the smallest method that does the job. An interaction event's schema must still stay
within the exportable rule subset.
