<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Export\RulesToJsonSchema;
use Hdruk\EventAnalytics\Schemas\ReferralLinkSchema;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ProductReferralLinkSchema;
use Illuminate\Validation\ValidationException;

final class ReferralLinkSchemaTest extends DefaultSchemaTestCase
{
    private const URL = 'https://example.org/dataset/1';

    // ── Failure and regression tests ─────────────────────────────────────────

    public static function invalidPayloads(): iterable
    {
        yield 'an unknown destination' => [self::referral(['destination' => 'elsewhere']), 'destination'];
        yield 'a javascript: URL' => [self::referral(['destination_url' => 'javascript:alert(1)']), 'destination_url'];
        yield 'no destination' => [array_diff_key(self::referral(), ['destination' => true]), 'destination'];
        yield 'no destination URL' => [array_diff_key(self::referral(), ['destination_url' => true]), 'destination_url'];
        yield 'no source path' => [array_diff_key(self::referral(), ['source_path' => true]), 'source_path'];
    }

    public function test_a_subclass_overriding_destinations_rejects_the_package_destinations(): void
    {
        $this->expectException(ValidationException::class);

        (new ProductReferralLinkSchema)->validate(self::referral(['destination' => 'gateway']), self::MAX_BYTES);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public static function validPayloads(): iterable
    {
        yield 'to the Gateway' => [self::referral()];
        yield 'to the CDS' => [self::referral(['destination' => 'cds'])];
    }

    public function test_it_exports_the_package_destinations(): void
    {
        $this->assertSame(['gateway', 'cds'], $this->exportedDestinations(new ReferralLinkSchema));
    }

    public function test_a_subclass_overriding_destinations_accepts_and_exports_its_own(): void
    {
        $schema = new ProductReferralLinkSchema;
        $payload = self::referral(['destination' => 'portal']);

        $this->assertSame($payload, $schema->validate($payload, self::MAX_BYTES));
        $this->assertSame(['portal'], $this->exportedDestinations($schema));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected function schema(): Schema
    {
        return new ReferralLinkSchema;
    }

    /**
     * A valid referral payload, with any fields replaced.
     *
     * @param  array<string, mixed>  $replace
     * @return array<string, mixed>
     */
    private static function referral(array $replace = []): array
    {
        return array_replace(['destination' => 'gateway', 'destination_url' => self::URL, 'source_path' => self::PATH], $replace);
    }

    /**
     * @return list<mixed>
     */
    private function exportedDestinations(ReferralLinkSchema $schema): array
    {
        return (new RulesToJsonSchema)->convert($schema->rules())['properties']['destination']['enum'];
    }
}
