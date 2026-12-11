<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Security;

use Closure;
use Hdruk\EventAnalytics\Security\DefaultInputSanitiser;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

final class DefaultInputSanitiserTest extends TestCase
{
    private const INVALID_UTF8 = "/about\xC3\x28";

    private const INVALID_VALUE = 'must be valid UTF-8.';

    private const INVALID_TYPE = 'must be text, a number, true, false, null, or a list or object of these.';

    private const INVALID_KEY = 'contains a key that is not valid UTF-8 or would be changed by sanitising.';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: array<array-key, mixed>, 1: string}>
     */
    public static function invalidUtf8(): iterable
    {
        yield 'a top-level value' => [['path' => self::INVALID_UTF8], 'path'];
        yield 'a nested value' => [['a' => ['b' => self::INVALID_UTF8]], 'a.b'];
        yield 'a list item' => [['keys' => ['ok', self::INVALID_UTF8]], 'keys.1'];
        yield 'a lone continuation byte' => [['path' => "\x80"], 'path'];
        yield 'an overlong encoding' => [['path' => "\xC0\xAF"], 'path'];
        yield 'a UTF-16 surrogate' => [['path' => "\xED\xA0\x80"], 'path'];
        yield 'a code point above U+10FFFF' => [['path' => "\xF4\x90\x80\x80"], 'path'];
        yield 'a truncated sequence' => [['path' => "/caf\xC3"], 'path'];
    }

    #[DataProvider('invalidUtf8')]
    public function test_invalid_utf8_is_rejected_on_its_key_not_repaired(array $input, string $path): void
    {
        $this->assertSame([$path => [self::INVALID_VALUE]], $this->errors($input));
    }

    /**
     * Only what JSON can decode to passes: an uploaded file, for example, reaches the input as an
     * object if a multipart request's files are merged in.
     *
     * @return iterable<string, array{0: Closure(): array<array-key, mixed>, 1: string}>
     */
    public static function nonJsonValues(): iterable
    {
        yield 'an object' => [fn (): array => ['filter' => new stdClass], 'filter'];
        yield 'an uploaded file' => [fn (): array => ['file' => UploadedFile::fake()->create('notes.txt')], 'file'];
        yield 'a Stringable object' => [fn (): array => ['path' => new HtmlString('/about')], 'path'];
        yield 'a closure' => [fn (): array => ['path' => fn (): string => '/about'], 'path'];
        yield 'a resource' => [fn (): array => ['path' => fopen('php://memory', 'r')], 'path'];
        yield 'a nested object' => [fn (): array => ['a' => ['b' => new stdClass]], 'a.b'];
        yield 'an object in a list' => [fn (): array => ['keys' => ['ok', new stdClass]], 'keys.1'];
    }

    /**
     * @param  Closure(): array<array-key, mixed>  $input  built in the test, as providers run before the application boots
     */
    #[DataProvider('nonJsonValues')]
    public function test_values_json_cannot_hold_are_rejected_on_their_key(Closure $input, string $path): void
    {
        $this->assertSame([$path => [self::INVALID_TYPE]], $this->errors($input()));
    }

    public function test_the_error_never_contains_the_value(): void
    {
        $value = self::SENTINEL."\xC3\x28";

        $this->assertStringNotContainsString(self::SENTINEL, json_encode($this->errors(['path' => $value]), JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
    }

    /**
     * @return iterable<string, array{0: array<array-key, mixed>, 1: string}>
     */
    public static function badKeys(): iterable
    {
        yield 'invalid UTF-8 at the top level' => [["key\xC3\x28" => 'x'], 'input'];
        yield 'a control character' => [["key\0" => 'x'], 'input'];
        yield 'surrounding whitespace' => [[' key' => 'x'], 'input'];
        yield 'a zero-width character' => [["ke\u{200B}y" => 'x'], 'input'];
        yield 'not NFC' => [["cafe\u{0301}" => 'x'], 'input'];
        yield 'a nested key' => [['a' => ["key\t" => 'x']], 'a'];
        yield 'two keys that would merge' => [['key' => 'x', "key\0" => 'y'], 'input'];
    }

    #[DataProvider('badKeys')]
    public function test_a_key_that_sanitising_would_change_is_rejected(array $input, string $path): void
    {
        $this->assertSame([$path => [self::INVALID_KEY]], $this->errors($input));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function cleaned(): iterable
    {
        yield 'NUL' => ["/ab\0c", '/abc'];
        yield 'other C0 controls' => ["/a\x01b\x1Fc", '/abc'];
        yield 'DEL' => ["/a\x7Fb", '/ab'];
        yield 'C1 controls' => ["/a\u{0080}b\u{0085}c\u{009F}d", '/abcd'];
        yield 'tab, newline and carriage return' => ["a\tb\nc\rd", 'abcd'];
        yield 'zero-width and directional marks' => ["a\u{200B}b\u{200C}c\u{200D}d\u{200E}e\u{200F}f", 'abcdef'];
        yield 'bidi embeddings and overrides' => ["a\u{202A}b\u{202B}c\u{202C}d\u{202D}e\u{202E}f", 'abcdef'];
        yield 'word joiner, invisible operators and isolates' => ["a\u{2060}b\u{2064}c\u{2066}d\u{2069}e", 'abcde'];
        yield 'byte order mark' => ["\u{FEFF}abc", 'abc'];
        yield 'NFC' => ["cafe\u{0301}", "caf\u{00E9}"];
        // Removing runs before normalising, or the letter and its accent would stay uncombined.
        yield 'NFC across a removed character' => ["cafe\u{200B}\u{0301}", "caf\u{00E9}"];
        yield 'NFC across a removed control character' => ["cafe\0\u{0301}", "caf\u{00E9}"];
        yield 'surrounding spaces' => ['  /about  ', '/about'];
        yield 'surrounding Unicode spaces' => ["\u{00A0}/about\u{3000}", '/about'];
        yield 'whitespace left after removing controls' => ["\t /about \n", '/about'];
    }

    #[DataProvider('cleaned')]
    public function test_strings_are_cleaned(string $value, string $expected): void
    {
        $this->assertSame(['value' => $expected], $this->sanitiser()->sanitise(['value' => $value]));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function keptAsTheyAre(): iterable
    {
        yield 'a hair space inside' => ["a\u{200A}b"];
        yield 'a narrow no-break space inside' => ["a\u{202F}b"];
        yield 'superscript zero, after the isolates' => ["a\u{2070}b"];
        yield 'already NFC' => ["caf\u{00E9}"];
        yield 'a URL' => ['https://example.org/a?b=c#d'];
        yield 'empty' => [''];
    }

    #[DataProvider('keptAsTheyAre')]
    public function test_clean_strings_are_unchanged(string $value): void
    {
        $this->assertSame(['value' => $value], $this->sanitiser()->sanitise(['value' => $value]));
    }

    public function test_nested_arrays_and_their_keys_are_handled(): void
    {
        $input = ['a' => ['b' => ['c' => " x\0 ", 'd' => ["\u{200B}y"]]], 'list' => ["\tz"]];

        $this->assertSame(
            ['a' => ['b' => ['c' => 'x', 'd' => ['y']]], 'list' => ['z']],
            $this->sanitiser()->sanitise($input),
        );
    }

    /**
     * Numbers, booleans and null, wherever they are: they hold no characters to clean. The
     * expected output is the input, unless strings beside them are cleaned.
     *
     * @return iterable<string, array{0: array<array-key, mixed>, 1?: array<array-key, mixed>}>
     */
    public static function numbersBooleansAndNull(): iterable
    {
        yield 'at the top level' => [['int' => 7, 'float' => 1.5, 'true' => true, 'false' => false, 'null' => null, 3 => 'x']];
        yield 'in a list' => [['values' => [7, -1.5, true, false, null, 0]]];
        yield 'in a nested object' => [['a' => ['b' => ['int' => 7, 'float' => 0.0, 'bool' => false, 'null' => null]]]];
        yield 'in a list of objects' => [['rows' => [['id' => 1, 'active' => true], ['id' => 2, 'active' => null]]]];
        yield 'in a list of lists' => [['grid' => [[1, 2.5], [true, null], []]]];
        yield 'beside strings' => [['mixed' => [7, 'x', null, ['y', false]]]];
        yield 'beside strings that are cleaned' => [
            ['row' => [' x ', 7, "y\0", true, ["\u{200B}z", null, 1.5], "cafe\u{0301}", false]],
            ['row' => ['x', 7, 'y', true, ['z', null, 1.5], 'café', false]],
        ];
    }

    /**
     * @param  array<array-key, mixed>|null  $expected  the input when null
     */
    #[DataProvider('numbersBooleansAndNull')]
    public function test_numbers_booleans_and_null_are_untouched(array $input, ?array $expected = null): void
    {
        $this->assertSame($expected ?? $input, $this->sanitiser()->sanitise($input));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function sanitiser(): DefaultInputSanitiser
    {
        return new DefaultInputSanitiser;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, list<string>>
     */
    private function errors(array $input): array
    {
        try {
            $this->sanitiser()->sanitise($input);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('Expected a ValidationException.');
    }
}
