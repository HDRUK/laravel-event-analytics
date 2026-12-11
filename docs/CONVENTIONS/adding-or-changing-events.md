# Adding or changing events

Every change to an event follows the [required change checklist](#required-change-checklist) at
the end of this page. Before adding an event, decide whether it belongs in your product or in the
package's defaults: see [Product or package events](product-or-package-events.md).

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
- **Empty text means "no value".** An empty or whitespace-only string is left out before the row
  is stored, for a property and for a list's values alike, and rejected under `required` (see
  below).
- **Values are stored normalised.** See [how properties are stored](#how-properties-are-stored).

### How properties are stored

Validation is as lenient as Laravel's own: `integer` accepts `"5"`, `" 5"` and `true`; `boolean`
accepts `1`, `0`, `"1"` and `"0"`; and no rule but `required` checks empty text. So server code,
and extractors reading query strings and route parameters (which are always strings), can track
values without casting them first.

What is stored is stricter. Once the properties pass validation, `Schemas\PropertyNormaliser`
normalises them:

| Validated value | Stored as |
|---|---|
| Under `integer` (or `int`) | An int: `"5"` → `5`, `true` → `1` |
| Under `boolean` (or `bool`) | `true` or `false`: `"0"` → `false`, `1` → `true` |
| An empty or whitespace-only string, under any rule | Left out, as if never sent; removed from a list's values. Under `required`, Laravel has already rejected it |
| Anything else, and nested properties | As validated |

If that changed anything, the properties are validated again, so what is stored always passes the
schema:

| Rules | Sent | Result |
|---|---|---|
| `'note' => ['string']` or `['nullable', 'string']` | `""` | Left out |
| `'note' => ['required', 'string']` | `""` | Rejected by `required` |
| `'tags.*' => ['string']` | `["a", ""]` | `["a"]` stored |
| `'tags.*' => ['required', 'string']` | `["a", ""]` | Rejected on `tags.1` |
| `'tags' => ['list', 'min:2']`, `'tags.*' => ['string']` | `["a", ""]` | Rejected: without `""`, `["a"]` is too short |
| `'code' => ['integer', 'digits:3']` | `"007"` | Rejected: stored as `7`, it fails `digits:3` |

**Why.** Reports filter and aggregate on stored properties. A count stored as `5` in one row, `"5"`
in the next and `""` in a third makes every report cast and guard against each form, and a filter
on one form silently misses the others. Normalising keeps tracking easy to call, from server code
as well as from front-ends, and keeps every row of an event in one shape. "No value" has one
form, a missing key, which both Laravel's `whereNull('properties->note')` and raw SQL's
`JSON_EXTRACT(...) IS NULL` match.

**`Rule::enum` values are stored as validated.** A case passed by server code is stored as its
backing value. But an int-backed enum's rule also accepts `"2"` and `true`, and those are stored as
sent: converting them would mean reading the rule's enum class from a property Laravel keeps
protected. Pass the case, or an int, from server code and extractors.

The exported JSON Schema is stricter than validation (it rejects `"5"` for an integer), so a
front-end that validates against it already sends the normalised form. What the server stores
passes the export, except for the enum values above; a parity test checks this for every
combination of the exportable rule subset. The export counts `""` towards a list's `min`, which the
server doesn't, so a front-end should leave empty values out rather than send `""`.

All of this is in `PropertyNormaliser`, called once, from `Schema::validate()`. To store values
exactly as validated instead, remove that call.

### Messages

A schema can override `messages()` to word its errors. **A message must never include the
value**: don't use Laravel's `:input` placeholder, or build a message from the input any other
way. Messages reach the tracking result, the endpoint's 422 response and strict mode's
exceptions, so a value in one would be logged or shown. The package's own rules and Laravel's
default messages never include values.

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

## Accepting events over HTTP

Make an event `interaction` only when a front-end must send it; keep everything else `server`,
the default. An `interaction` event can still be tracked by server code and middleware, so one
action needs one key. But it is also accepted from **anyone** who can call
`POST {prefix}/tracked_events` and passes its checks, and its name and property rules are
listed for the front-end, so choose who may send it:

```php
'clicks.clicked_collection_link' => [
    'schema' => \App\Tracking\Schemas\CollectionLinkSchema::class,
    'channel' => Channel::Interaction,
    'subject_types' => [TrackingSubject::Dataset],  // the subjects a request may name
    'requires_auth' => true,                        // 401 without a user
    'ability' => 'track-collection-click',          // a gate ability, given the subject
],
```

- **`requires_auth`** turns away requests with no user. Leave it `false` for events anonymous
  visitors send, such as page views.
- **`ability`** names a gate ability (`Gate::define()` or a policy method) the user must pass. If
  the request names a subject, the ability is given its record; a failure then answers 404, the
  same as a missing record, so a caller can't find out which records exist.
- **Allowing a subject over HTTP.** If the model is new, add a case to your `subjects` enum
  (the class named in the config's `subjects`), with its `modelClass()`. Then list that case,
  never a string, in the event's `subject_types`. A request names the subject by the case's
  backing value and the record's route key, `{"type": "dataset", "id": 123}`, and the record is
  looked up with the model's `resolveRouteBinding()`. A missing record answers 404.

See [the tracking endpoint](../SETUP/configuration.md#the-tracking-endpoint) for each key, and
[Security](security.md#check-order) for the order the checks run in.

## Tracking routes with middleware

Two middleware track a route's requests for you, after the response has been sent:

- **`track-event:{key}`** tracks the events you list on the routes you add it to:
  `Route::get('/datasets', ...)->middleware('track-event:datasets.listed')`, or
  `track-event:datasets.listed,datasets.searched` for more than one. A route group's entry and
  the route's own are combined, and each event is tracked once per request. An unregistered key
  is reported as `Failed(unknown_event)`, and the route's other events are still tracked. An
  entry with no key is a setup error: it throws in strict mode, and otherwise tracks nothing.
- **`TrackRegisteredRoutes`** tracks every event whose `routes` patterns match the route's name
  (see [Events](../SETUP/configuration.md#events)). It isn't added to any group: add it
  yourself, globally or to a group. On a route no event names it costs an in-memory lookup and
  nothing else, so it is safe to add globally.

Only successful (2xx) and redirect (3xx) responses are tracked. For any other, the route's action
didn't happen, so nothing is extracted, validated, written or reported. There is no setting to
track failures: to record one, such as denied access, track a separate `server` event where your
code handles it.

### Extractors

The event's schema builds the row from the request and the response, with two optional methods
that receive a `Hdruk\EventAnalytics\Tracking\TrackingContext`:

```php
final class DatasetsListedSchema extends Schema
{
    public function rules(): array
    {
        return [
            'filter_keys' => ['list', 'max:50'],
            'filter_keys.*' => [new Identifier],
            'result_ids' => ['list', 'max:500'],
            'result_ids.*' => ['integer'],
            'result_total' => ['nullable', 'integer'],
        ];
    }

    public function fromHttp(TrackingContext $ctx): array
    {
        return [
            'filter_keys' => array_keys((array) $ctx->query('filter', [])),
            'result_ids' => $ctx->responseJson('data.*.id') ?? [],
            'result_total' => $ctx->responseJson('meta.total'),
        ];
    }

    public function subjectFromHttp(TrackingContext $ctx): ?Model
    {
        return null; // for example $ctx->route('dataset'), a route-bound model
    }
}
```

The context gives `request()`, `response()`, `status()`, `route($param)`, `query($key)`,
`input($key)` (the body, never the query string or files) and `responseJson($path)`. Keys and
paths use dot notation, and `responseJson()` accepts `data_get()` wildcards. The rules:

- **What an extractor returns is untrusted.** It is sanitised, then validated against
  `rules()`, and only keys with a rule are stored. Never return `$request->all()`, a whole
  response body, passwords, tokens or free text. Use the hardened rule classes for strings
  from the request (see [Security](security.md#the-rule-classes)).
- **Extractors run after the response has been sent**, in the same process, so the request and
  response are never serialised, even for `queue`. They add nothing to the response time but
  still use the worker, so keep them cheap. The row's time is when the response was served.
- **`responseJson()` decodes the body once**, the first time it is read. It is `null` for a
  response that isn't JSON, or is streamed or a file.
- **A response holds one page.** Its IDs are only that page's: store a total, such as
  `meta.total`, when reports need the full count. A long list may need the event's own
  `max_properties_bytes`.
- **The causer** is the user the resolver finds for the request.
- **An extractor runs only while tracking and the event are on.** If it throws, the response is
  unchanged: a `ValidationException` is reported like invalid input, and anything else as
  `Failed(invalid_properties)` from `fromHttp()` or `Failed(invalid_subject)` from
  `subjectFromHttp()`, with only the exception's class. In strict mode the middleware throws
  instead, after the response.

## Tracking from server code

Use the `EventAnalytics` facade, or inject `Hdruk\EventAnalytics\Tracking\EventTracker`: both
give the same singleton, with the same typed methods. The facade needs no constructor change, so
it suits most calls, including observers and listeners. Injecting shows the dependency in the
constructor, which some teams prefer in services. `EventTracker` is `final`, so neither can be
mocked: test what's written to `activity_log`.

Each method returns a `TrackResult` (`Written`; `Deferred` or `Queued` in those write modes;
`Skipped` or `Failed`, with a reason), and never
throws for bad input outside strict mode, so tracking can't break the request it runs in.

| Method | For |
|---|---|
| `viewed`, `created`, `updated`, `deleted`, `restored` | An event about a model: the key is `{$logName}.{verb}`. `updated()` stores `before` and `after`. |
| `custom($logName, $event, …)` | Any other server event, such as `downloads.metadata_downloaded` with a `Dataset` subject. |
| `track($key, …)` | The key-based entry the package's endpoint and middleware use. Prefer the methods above. |
| `validate($key, …)` | Checks an event and its properties without writing, and throws for bad input in every mode. |

```php
use Hdruk\EventAnalytics\Facades\EventAnalytics;

EventAnalytics::created('datasets', $dataset);
EventAnalytics::updated('datasets', $dataset, ['status' => 'draft'], ['status' => 'active']);
EventAnalytics::custom('downloads', 'metadata_downloaded', $dataset);
```

- **A verb's subject must match its log name.** `created('users', $user)` looks up the
  `subjects` case whose value is the singular log name (`user`), and the subject must be an
  instance of that case's `modelClass()`. A subject of another class, a log name with no
  matching case, or no `subjects` enum at all gives `Failed(invalid_subject)`. A verb call with
  no subject isn't checked, and neither are `custom()` and `track()`, whose log names (such as
  `downloads`) needn't name a model.
- **Track after the operation succeeds.** A call is recorded as soon as the code reaches it,
  even if the request fails later. Record a failure as its own `server` event.
- **Track each event in one place**: the endpoint, middleware, a verb or `custom()`. The same
  action tracked in two places is counted twice. As a suggestion, keep your product to a few of
  these approaches: it also makes it easier for maintainers to see which events are tracked
  where.
- **The causer** is the signed-in user by default (see
  [The causer](../SETUP/configuration.md#the-causer)), and the time is when the call runs.
- **Only `track()` takes options** (`causer` and `created_at`), because its main callers, the
  package's endpoint and middleware, need to pass what they captured earlier:
  - the endpoint has already resolved the user for its auth checks, so it passes that user,
    and the stored causer is the user who was checked;
  - middleware tracks after the response is sent. It passes the time it captured while
    handling the request, so the row records when the request was served, not when the
    tracking ran; and it passes the user its resolver finds for the request it was given, so
    the causer always belongs to that request.

  The verbs and `custom()` are called during the operation itself, where the signed-in user and
  the current time are already right, so they take no options. Server code that must
  attribute someone else, such as a queued job acting for a user, calls `track()` with
  `['causer' => $user]`, or `['causer' => null]` for no one.
- **An event's description** is fixed by its config. To describe an action differently, add an
  event for it.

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

## Required change checklist

Any addition, change or removal of an event, schema, default or behaviour must:

1. **Have tests written first**: a failure or regression test and the happy path, including a
   row-format assertion for the affected event (see [Testing](testing.md#testing-a-new-event)).
2. **Be classified for versioning**: decide whether it is a PATCH, MINOR or MAJOR change before
   merging (see "Versioning and releases" in `CONTRIBUTING.md`), and hold breaking changes for a
   MAJOR release.
3. **Be documented**: the conventions, setup or architecture docs, and `CHANGELOG.md`. If the
   config stub changed, bump `config_version` and add the "Upgrading: config changes" snippet,
   because projects must apply it by hand.
4. **Request an update to the event tracking spreadsheet**, following
   [Requesting reporting updates](requesting-reporting-updates.md): send the request to the
   contact named there, with the information it lists.
5. **Request an update to the reporting impact register** if the change could change what
   existing reports see, following the same doc. That includes renames, removed keys, a changed
   write mode, changed switches and changed counts.

The pull request template repeats this checklist.
