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
