## What this changes

<!-- What changed and why. Link no internal documents or tickets: this repository is public. -->

## Version classification

<!-- PATCH, MINOR or MAJOR (see "Versioning" in CONTRIBUTING.md). Breaking changes wait for a MAJOR release. -->

## Change checklist

Any addition, change or removal of an event, schema, default or behaviour must:

- [ ] **Have tests written first**: a failure or regression test and the happy path, including a row-format assertion for the affected event.
- [ ] **Be classified for versioning**: PATCH, MINOR or MAJOR, decided before merging; breaking changes are held for a MAJOR release.
- [ ] **Be documented**: the conventions or setup docs, `CHANGELOG.md`, and `docs/ARCHITECTURE/decisions.md` if a decision changes. If the config stub changed, `config_version` is bumped and the "Upgrading: config changes" snippet is added, because projects apply it by hand.
- [ ] **Request an update to the event tracking spreadsheet**, following `docs/CONVENTIONS/requesting-reporting-updates.md`.
- [ ] **Request an update to the reporting impact register** if this could change what existing reports see (renames, removed keys, a changed write mode, changed toggles, changed counts), following the same doc.

## Local gates

- [ ] `composer check` passed locally (Pint, PHPStan, the full suite including the `performance` group, Infection, `composer validate --strict` and `composer audit`).
- [ ] If an AI tool was used, `AI_TRANSPARENCY.md` is updated.

## URL report

<!-- Paste the output of `composer urls`. A developer reviews it: the only real URLs allowed are the
package's own repository URL (in docs/ and README.md) and the standards URLs listed in CONTRIBUTING.md. -->

```
```
