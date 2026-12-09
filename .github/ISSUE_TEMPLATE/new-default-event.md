---
name: New default event
about: Propose an event for the package's default config stub
labels: new-default-event
---

<!--
A default event belongs in the package only if all of these are true:
- more than one product needs it, or it is part of a cross-product journey;
- its schema uses only generic data (no product models, subject types or product-specific values);
- reports need to compare it across products.
Otherwise, define it in the product. See docs/CONVENTIONS/product-or-package-events.md.
Do not include personal data, internal links or real hostnames.
-->

## Proposed key

<!-- `log_name.event`, snake_case, plural log name, e.g. `pages.viewed` -->

## Channel

<!-- `interaction` (a front-end sends it) or `server` (back-end only) -->

## Purpose and the report it feeds

## Properties

| Property | Rule (e.g. `Identifier`, `SafePath`) | Required | Meaning |
|---|---|---|---|
| | | | |

## Subject

<!-- None, or the kind of model the event is about -->

## Causer

<!-- Signed-in user, or none -->

## Products that need it
