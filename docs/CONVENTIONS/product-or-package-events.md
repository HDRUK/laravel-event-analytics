# Product or package events

An event can be defined in the product that tracks it, or shipped by this package as a default
in the config stub. Most events belong in the product.

## When to ask for a new default

Add an event to the package's defaults (the stub and a schema class) only if **all** of these are
true:

- more than one product needs it, or it is part of a journey that crosses products;
- its schema uses only generic data: no product models, no product-specific subject types
  (`TrackableSubject` cases) and no product-specific values;
- reports need to compare it across products.

## Otherwise, define it in the product

A product event is the product's own schema class plus an entry in its published
`config/event-analytics.php`. See [Adding or changing events](adding-or-changing-events.md).

A product event can be promoted to a default later. Keep the same key and the same property
shape when it moves, so reports don't break.

## How to ask for a new default

Open an issue with the **New default event** template, giving:

- the proposed key (`log_name.event`) and channel (`interaction` or `server`);
- its purpose, and the report it feeds;
- its properties, with their rules;
- the subject and the causer;
- the products that need it.

Adding a default is a MINOR release. Package upgrades never change a project's config, so each
project copies the new entry into its own `config/event-analytics.php` by hand, from the
release's "Upgrading: config changes" section (see [Upgrading](../SETUP/upgrading.md)).
