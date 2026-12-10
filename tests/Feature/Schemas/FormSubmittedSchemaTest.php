<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Schemas\FormSubmittedSchema;
use Hdruk\EventAnalytics\Schemas\Schema;

final class FormSubmittedSchemaTest extends DefaultSchemaTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public static function invalidPayloads(): iterable
    {
        yield 'upper case' => [['form' => 'Contact'], 'form'];
        yield 'no form' => [[], 'form'];
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public static function validPayloads(): iterable
    {
        yield 'a form name' => [['form' => 'contact_us']];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected function schema(): Schema
    {
        return new FormSubmittedSchema;
    }
}
