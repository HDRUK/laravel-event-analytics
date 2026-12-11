# Security

## Input hardening

Everything posted to the tracking endpoint, and everything a middleware extractor reads from a
request or response, is **untrusted input** that ends up in `activity_log`. From there, BI tools
read it, analysts may export it to CSV or Excel, and an admin UI could display it.

**Validate strictly on the way in, normalise lightly, and escape on the way out.** Values are not
HTML-encoded before storage, because that corrupts data and leads to double encoding. Consumers
escape for their own context (see [Using tracked event data](../REPORTING/using-tracked-event-data.md#displaying-values-safely)).

### The sanitiser

`DefaultInputSanitiser` runs on every string in untrusted input, array keys included, before
validation:

1. Rejects invalid UTF-8. It never repairs it.
2. Removes control characters (C0, DEL and C1), including NUL, tab and newline: no default
   property needs them.
3. Removes bidi and invisible formatting characters (U+200B–U+200F, U+202A–U+202E, U+2060–U+2069,
   U+FEFF), which can disguise a value.
4. Normalises Unicode to NFC. This runs after removing, so a removed character between a letter
   and its accent can't keep them apart.
5. Trims surrounding whitespace, Unicode spaces such as U+00A0 included.

It never changes what a value means: it doesn't escape or truncate. Anything it can't clean
safely is rejected with a validation error on that key, and the error never includes the value.
A key that cleaning would change is rejected rather than cleaned, so two keys can never merge into
one. Numbers, booleans and `null` are left as they are: they hold no characters to clean, and
validation checks their type. Anything JSON can't decode to, such as an object (an uploaded file,
for example) or a resource, is rejected.

Direct service calls from server code are trusted and skip the sanitiser, but are still
validated.

**Replacing it.** Set `http.sanitiser` to a class implementing `SanitisesInput`, for example a
stricter one. It can't be switched off. A replacement must:

- reject input by throwing `ValidationException` on the offending key, never by returning it
  unchanged;
- reject invalid UTF-8 rather than repair it;
- never change a value's meaning, and never let two keys merge;
- keep values out of its error messages.

The simplest safe way is to wrap `DefaultInputSanitiser` and add your own checks after it.

### The rule classes

`Hdruk\EventAnalytics\Rules` has four rules for strings from the front-end or from request data.
Each one exports, as JSON Schema, exactly the pattern and maximum length it enforces.

| Rule | Use it for | Accepts |
|---|---|---|
| `Identifier` | machine identifiers: form names, filter keys | `^[a-z0-9_]+$`, at most 64 characters |
| `SafePath` | a page path on the site | an RFC 3986 path starting with a single `/`, with no query string or fragment, at most 2,048 characters |
| `SafeUrl` | a link, internal or external | an `http` or `https` URL (lower-case scheme) with no username or password, at most 2,048 characters. Query strings and fragments are allowed. Spaces, `<`, `>` and `"` must be percent-encoded (`%20`, `%3C`, `%3E`, `%22`), as browsers send them |
| `SafeText` | free text, only when an event can't do without it | at most `max` characters (required); no leading `=`, `+`, `-`, `@`, tab or carriage return; no `<` or `>` |

Why plain `string` and `url` aren't used for front-end data:

- `string` accepts anything, including `<script>`, quotes and formula prefixes.
- `url` accepts `javascript:` and `data:` URLs and `user:pass@` credentials.
- `SafePath` rejects `?` and `#`, so query strings, which often carry tokens or personal data, are
  never stored, and it rejects `//host`, which would point at another site.

`SafeText`'s check on leading tab and carriage return matters for server calls: the sanitiser
already removes both from untrusted input.

### Your own rule class

When none of the four fits, extend `HardenedRule` rather than using `regex:`, which interaction
schemas can't use. The pattern you give is the one the server enforces and the one exported to
the front-end, so the two can't drift apart.

```php
use Hdruk\EventAnalytics\Rules\HardenedRule;

final class DatasetCode extends HardenedRule
{
    protected function pattern(): string
    {
        // The syntax PHP and JavaScript share, without delimiters or flags.
        return '^[A-Z]{3}-[0-9]{4}$';
    }

    protected function maxLength(): int
    {
        return 8;
    }

    protected function message(): string
    {
        // Name the attribute, never the value.
        return 'The :attribute must be a dataset code such as ABC-1234.';
    }

    protected function passesServerChecks(string $value): bool
    {
        // None: the pattern and the maximum length are the whole rule.
        return true;
    }
}
```

Test it as the package tests its own rules: every value you test should give the same answer
from the rule and from its exported pattern, including values at and over the maximum length.

## The tracking endpoint

### Threats and how the endpoint handles them

| Threat | How it is handled |
|---|---|
| SQL injection | Not reachable: rows are written through Spatie and Eloquent with bound parameters, and `properties` is stored as JSON. Raw SQL isn't allowed in the package, and a test scans `src/` for it |
| A caller setting server-owned columns (`causer_id`, `log_name`, `created_at`, `description`, …) | The body may hold only `event`, `subject` and `properties`. Any other top-level key gets a 422 and is never stored. Only the tracker sets columns |
| Oversize or deeply nested bodies | The body's size is checked against `http.max_body_bytes`, from `Content-Length` and from the body itself, before the JSON is decoded (413). The JSON is then decoded with a depth limit of `http.max_json_depth` (422). Properties are checked against `max_properties_bytes` after validation (422) |
| Invalid UTF-8, NUL and control characters, invisible or spoofing characters | [The sanitiser](#the-sanitiser) |
| Stored XSS, dangerous URLs, paths to other sites, query strings, spreadsheet formulas | [The rule classes](#the-rule-classes), and escaping on output |
| Probing which records exist | The [check order](#check-order) below |
| Probing whether tracking is on | While tracking is off, both routes answer exactly as an undefined route would (below) |
| Reading the schemas without the token | The schema route answers an undefined route's 404 to anyone without it ([the schema route](#the-schema-route)) |

Malformed JSON is logged at `debug` level, with the reason only, never the body.

### When tracking is off

`EnsureTrackingEnabled` runs first on both routes, before any middleware you configure, and you
can't remove it. While tracking is off it answers with the router's own 404 for an undefined
route, so the response is the same as for a path that doesn't exist, and nothing else runs: no
authentication, no size check, no rate limit. Tracking is off when:

- the global switch is off, or Spatie's logging is (`activitylog.enabled` is `false`, or
  `activity()->disableLogging()` was called);
- the config is invalid (the one validation line is logged, as for any use);
- the tracking gate throws. That is reported, without the event key, which isn't known yet.

The response matches an undefined route's only when `app.debug` is off, as it must be in
production. With debug on, Laravel adds the exception's details, which differ.

### Check order

While tracking is on, for a request that passes the size check, the endpoint:

1. resolves the user (`http.user_resolver`);
2. applies the rate limit;
3. decodes the JSON, sanitises the `event`, `subject` and `properties` values, and checks the
   body's shape: the event must be an enabled `interaction` event, and a subject's type must be
   listed in the event's `subject_types`;
4. if the event has `requires_auth` and there is no user, answers 401;
5. if the body names a subject, looks it up by its route key, and answers 404 if it doesn't
   exist;
6. checks the event's `ability`, if it has one. A failure answers 404 when the body names a
   subject, the same as a missing record, and 403 when it doesn't;
7. tracks the event, which validates the properties (422 if they are invalid).

Authentication comes before the record lookup, so a 401 never says whether a record exists. A
failed ability on a subject gives the same 404 as a missing record, so a caller can't find out
which records exist by comparing 403 and 404 answers. The properties are validated last, so a
caller who may not send the event never sees its validation messages.

**The trade-off:** for events with a subject, a caller can't tell "forbidden" from "not found".
Use your own logs to debug.

An unknown event, an event switched off for this event only, and a `server` event all get the
same 422, so a caller can't tell them apart.

If the user resolver, the settings repository or the write throws, the endpoint reports it and
answers 404, as if tracking were off. It never answers 500 for anything a caller sends.

### Rate limiting and the IP it sees

The limit is `http.rate_limit_per_minute` requests a minute, counted per signed-in user, or per
client IP for anonymous requests. It is applied after the user is resolved, so a signed-in user
never shares an IP's count. The counts are held in Laravel's rate-limiter cache store (`cache.limiter`, or your default store).

The package uses the IP Laravel gives it and doesn't look behind it. That matters for how the
front-end sends events:

- **Straight from the browser:** each anonymous visitor has their own limit, but they can see
  the request and its data.
- **Through the front-end's own server:** the endpoint sees the server's IP, so all anonymous
  visitors share one limit. This is by design: the server keeps visitors' IPs away from the
  back-end, so the data isn't linked to them, and it means anonymous visitors can't be limited
  one by one. Set `http.rate_limit_per_minute` for the server's total anonymous traffic.

If your app runs behind a proxy or load balancer, configure Laravel's trusted proxies, or every
request will appear to come from the proxy.

### The schema route

The schema route is for front-end servers, never browsers. It is off by default.

- **The token.** A request must send the value of `http.routes.schemas.token` in the
  `X-Event-Analytics-Token` header. It is compared in constant time. A missing or wrong token
  gets the same 404 as an undefined route, before your route middleware runs and before any
  event is read.
- **It fails closed.** With no token configured (unset or empty), every request gets the 404.
- **The token is read from the config**, never from env at request time, so it keeps working
  after `php artisan config:cache`. By default the config takes it from
  `EVENT_ANALYTICS_SCHEMA_TOKEN`.
- **No IP allow-list.** To limit which servers may call it, add your own middleware to
  `http.routes.schemas.middleware`. It runs after the token check.
- **No CORS headers.** The package sets none. Laravel's own CORS middleware adds them to every
  path in `cors.paths` in `config/cors.php`, which by default includes `api/*`, and so the
  schema route at its default prefix. Leave the schema route's path out of `cors.paths`.

### Your responsibilities as the host

- **Cap the body size at the web server.** Your app's global middleware, such as Laravel's
  `TrimStrings` and `ConvertEmptyStringsToNull`, may decode the body before the package's size
  check runs.
- **Keep `app.debug` off in production**, so the endpoint's 404 matches an undefined route's.
- **Keep the schema token secret**, out of version control and out of any browser, and leave the
  schema route out of `cors.paths`.

## The artisan commands

The `event-analytics:*` commands (see [commands](../SETUP/commands.md)) aren't restricted to
particular users or roles. Artisan runs from a server shell, where there is no signed-in user of
the application to check, and anyone who can run it can already read `.env`, the config and the
database, so a check would add nothing. The real controls are who has shell access, deployment
users with only the access they need, and auditing shell access. The commands never print the
schema token, connection details, config values or environment values.

## For consumers of `activity_log`

Guidance for people who read, display or export tracked events, such as escaping values and
neutralising spreadsheet formulas, is in
[Using tracked event data](../REPORTING/using-tracked-event-data.md), written for
non-developers. Keep it there rather than repeating it here, so there is one version.

## Personal data

Free text can carry personal data, so `SafeText` is opt-in per event, with a mandatory maximum,
and an event that uses it needs a privacy review. The default events store identifiers only.

**The causer is personal data.** `causer_type` and `causer_id` identify a user, so they are
personal data under data protection law such as UK GDPR. The package doesn't prune
`activity_log`: each product sets its own retention and confirms its lawful basis, with its data
protection officer. This is not legal advice.

**Rate-limit counts are personal data too.** Anonymous requests are counted under the
client's IP address, in Laravel's rate-limiter cache store, for one minute. Include them in your product's
assessment.

**Letting users decline attribution.** A product that lets users opt out supplies its own
`ResolvesTrackingUser` (`http.user_resolver`) that returns `null` for them. Every call that
doesn't pass a `causer` option uses the resolver, so their rows have no causer. Server code that
passes `causer` itself must check the user's choice first.

**Reports and errors carry no values.** Tracking failures are reported with the event key, the
status, the reason and the class of the exception, never its message (see
[the error table](../ARCHITECTURE/overview.md#errors)). A queued job that fails is stored in your
`failed_jobs` table with that same exception, so its `exception` column holds no values.
**Its `payload` column does**: the job holds the event's properties and the subject's and
causer's IDs, as every queued job holds its data. Prune `failed_jobs` (for example with
`queue:prune-failed`) on the same retention as `activity_log`, and keep the jobs table, or your
queue's store, under the same access controls. A schema's validation messages must not
include values either (see
[Messages](adding-or-changing-events.md#messages)).
