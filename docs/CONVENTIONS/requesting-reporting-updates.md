# Requesting reporting updates

Two internal documents describe the tracked events for the people who build reports. They are
maintained outside this repository, and the repository never links to them:

- the **event tracking spreadsheet**, which lists every event and what its properties mean;
- the **reporting impact register**, which records every change that could change what an
  existing report sees.

Most changes to an event need an update to both. One request can cover both documents.

## Who to send requests to

Send your request to: [TODO: insert contact manually]

Send it before the release that ships the change, so both documents are up to date when it takes
effect.

## The event tracking spreadsheet

**Needed for** any change on the
[change checklist](adding-or-changing-events.md#required-change-checklist) that adds, changes,
removes, enables or disables an event, or changes its properties.

Include:

- the event key (`log_name.event`);
- the type of change: added, changed, removed, enabled or disabled;
- the channel: `interaction` or `server`;
- each property, and what it means;
- the subject (the kind of model the event is about, or none) and the causer (the signed-in user,
  or none);
- the products affected;
- the package version that ships the change, and the date it takes effect.

## The reporting impact register

**Needed for** any change that could change what existing reports see:

- a renamed event or property key;
- a removed property key;
- changed property rules;
- a changed write mode;
- changed switches or defaults, such as an event enabled or disabled by default;
- anything that changes how many rows are written.

Include:

- the event keys affected;
- what changes for reports;
- whether the change is additive or breaking for reports;
- the package version and the date it takes effect;
- any steps reports need to take, such as filtering by date to separate rows written before and
  after the change.
