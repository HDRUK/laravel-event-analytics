# Using tracked event data

For analysts, report builders and anyone who reads, exports or displays tracked events. No
knowledge of the code is needed.

## What an event is

Each tracked event has a key made of two parts, `log_name.event`, for example `pages.viewed` or
`searches.filtered`. The first part groups related events; the second says what happened.

Each event stores a small set of **properties**: named values describing what happened, such as
the path of the page viewed. Every property is checked before it is stored, and anything without
a check is dropped, so a property only ever holds the kind of value listed for it below.

## The default events

A product starts with these events and may change, switch off or add to them. To see which events
each product tracks, with their properties and what each property means, use the **event tracking
spreadsheet**: the central list, updated with every change to an event. Changes that could affect
existing reports, such as a renamed event or a changed rule, are also recorded in the **reporting
impact register**. Both are internal documents, so they aren't linked from here.

| Event | What it records | Properties | Switched on by default |
|---|---|---|---|
| `pages.viewed` | A page was viewed | `path`: the page's path, e.g. `/about` | Yes |
| `clicks.clicked_referral_link` | A link to another service was clicked | `destination`: where it went (`gateway` or `cds` by default); `destination_url`: the full link; `source_path`: the page the link was on | Yes |
| `users.created` | A user account was created | None | Yes |
| `enquiries.submitted` | An enquiry was sent | None | Yes |
| `clicks.clicked_internal_link` | A link within the site was clicked | `destination_path`: the page it went to; `source_path`: the page the link was on | No |
| `forms.submitted` | A form was submitted | `form`: the form's name, e.g. `contact_us` (never what was typed into it) | No |
| `searches.filtered` | Search filters were used | `filter_keys`: the names of the filters used, e.g. `publisher` (never the search terms or the values chosen) | No |

**Switched on is not the same as recorded.** Installing the package doesn't make any event appear
in the data: each one also has to be sent, and until it is, it has no rows, even while switched
on.

- **Server events** (`users.created` and `enquiries.submitted`) are sent by the product's own
  server code, at the point where the action succeeds. A product's developers add each call.
- **Interaction events** (the others) are sent by the product's front-end to the package's
  tracking endpoint, usually through the front-end's own server. They are recorded only once the
  front-end has been set up to send them.

So a missing event usually means it hasn't been set up in that product yet, not that nothing
happened. The event tracking spreadsheet records which events each product sends.

What the values look like:

- **Paths** start with `/` and never include a query string (the part after `?`) or a fragment
  (after `#`), so `/search?q=term` is never stored.
- **Names** such as form and filter names are lowercase letters, digits and `_` only.
- **Links** are full `http` or `https` addresses. They may include a query string, with special
  characters encoded (`%20` for a space).
- **Text is cleaned before it is stored:** invisible characters and line breaks are removed, and
  spaces at either end are trimmed. A value that couldn't be cleaned safely was rejected, so it
  never appears.

### How exact the counts are

An event is recorded only when the code that sends it actually runs, and every value is checked
before it is stored. Neither kind of event is an exact count of everything that happened:

- **Interaction events** (all the default events except `users.created` and
  `enquiries.submitted`) are sent by web pages. Anyone able to use the site can send them, so
  their counts can include requests that weren't real use.
- **Server events**, and events recorded for requests to the product's API, are recorded only when
  that server code runs. A response served from a cache (by the API, the front-end, a browser or
  a content delivery network) doesn't run it, so a repeat request answered from a cache, such as a
  second visit to a list of datasets, isn't recorded.

- **Some events are written a little later**, after the page or API response has been sent, or
  by a background process. Their time is still when the event happened. If that later write
  fails, it is retried where possible and the failure is reported to the product's developers,
  but the event may be missing.

Treat counts as indications of use rather than exact audit figures. When counts differ between
products, or change suddenly over time with no change in the events, a difference in caching is
one likely reason.

## How an event is stored

Each event is one row in the product's `activity_log` table:

| Column | Holds |
|---|---|
| `log_name`, `event` | The two parts of the event's key: `pages` and `viewed` for `pages.viewed` |
| `description` | A fixed label: by default the singular first part, `_`, and the second part (`page_viewed`); a product can set its own per event |
| `subject_type`, `subject_id` | The record the event is about, such as a dataset, if it has one |
| `causer_type`, `causer_id` | The signed-in user who caused it, if user tracking is on for the event; otherwise empty |
| `properties` | The event's properties, as JSON. Each property is stored in one form for every row of the event: numbers as numbers, true/false as `true` or `false`, never as text such as `"5"` or `"1"`. A property with no value is left out, never stored as empty text such as `""` |
| `created_at`, `updated_at` | When it happened, in the product's timezone, even if the row was written later |
| `batch_uuid` | Always empty for these events |

Other rows in `activity_log` may come from the product's own logging: filter by `log_name` and
`event` to count tracked events.

## Displaying values safely

Values are stored exactly as they were checked: they are not made safe for any particular use in
advance. Whoever displays or exports them must do that step.

- **On a web page or in a dashboard:** escape values for HTML. The checks already reject `<`, `>`
  and quotes where they don't belong, but escaping when displaying is still required.
- **When exporting to CSV or Excel:** spreadsheet programs may run a value that starts with `=`,
  `+`, `-`, `@`, a tab or a carriage return as a formula. Put a `'` in front of any such value
  when exporting.

## Personal data

- The default events store identifiers (paths, names, links), never free text.
- An event linked to a signed-in user is personal data under data protection law (for example UK
  GDPR). Retention and deletion of tracked events are each product's responsibility; check how
  long your product keeps them, and its lawful basis, with its data protection officer. This
  note is not legal advice.
- A product may add events that store free text. Those need a privacy review before they are
  added; the event tracking spreadsheet lists each event's properties, so it shows which events
  do.

## More detail

For developers: [writing a schema](../CONVENTIONS/adding-or-changing-events.md) and
[input hardening](../CONVENTIONS/security.md).
