<?php

namespace Hdruk\EventAnalytics\Config;

use BackedEnum;
use Closure;
use Hdruk\EventAnalytics\Config\ConfigMessages as Message;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Illuminate\Database\Eloquent\Model;
use ReflectionEnum;
use Throwable;

/**
 * The rules for the `subjects` setting and each event's `subject_types`.
 *
 * Use a new instance for each validation: it keeps the broken cases of each subjects enum it has
 * checked, so each case's modelClass(), which is project code, runs once per validation however
 * many events list it.
 *
 * @internal
 */
final class SubjectRules
{
    /**
     * brokenCases() results by enum name.
     *
     * @var array<string, list<TrackableSubject&BackedEnum>|null>
     */
    private array $brokenCases = [];

    /**
     * The `subjects` rule: null, or a string-backed enum implementing TrackableSubject whose every
     * case names an existing Eloquent model. Every case is checked, not only the ones events list,
     * so a broken case is found before an event starts using it.
     *
     * @return Closure(mixed): (non-empty-string|list<non-empty-string>|null)
     */
    public function subjects(): Closure
    {
        return function (mixed $v): string|array|null {
            if ($v === null) {
                return null;
            }

            $broken = $this->brokenCases($v);

            if ($broken === null) {
                return Message::format(Message::SUBJECTS_ENUM, ['interface' => TrackableSubject::class]);
            }

            return $broken === [] ? null : array_map(
                fn (BackedEnum $case): string => Message::format(Message::SUBJECT_CASE, ['case' => self::caseName($case)]),
                $broken,
            );
        };
    }

    /**
     * The `subject_types` rule. Its entries must be cases of the `subjects` enum, so there must be
     * none while `subjects` is null. When `subjects` is invalid, that is the problem reported, and
     * the entries are only checked to be an array. An entry that is a broken case (see
     * subjects()) is a problem here too, naming the case, so the events it affects are named.
     *
     * @param  mixed  $subjects  the config's `subjects` setting
     * @return Closure(mixed): (non-empty-string|null)
     */
    public function subjectTypes(mixed $subjects): Closure
    {
        if ($subjects === null) {
            return fn (mixed $v): ?string => $v === [] ? null : Message::SUBJECT_TYPES_WITHOUT_SUBJECTS;
        }

        $broken = $this->brokenCases($subjects);

        if (! is_string($subjects) || $broken === null) {
            return fn (mixed $v): ?string => is_array($v) ? null : Message::ARRAY;
        }

        // Built once for all events.
        $expected = Message::format(Message::SUBJECT_TYPES, ['enum' => class_basename($subjects)]);

        return function (mixed $v) use ($subjects, $broken, $expected): ?string {
            if (! is_array($v)) {
                return $expected;
            }

            foreach ($v as $item) {
                if (! $item instanceof $subjects) {
                    return $expected;
                }
            }

            $listed = array_filter($broken, fn (TrackableSubject $case): bool => in_array($case, $v, true));

            return $listed === [] ? null : Message::format(Message::SUBJECT_TYPES_BROKEN_CASES, [
                'cases' => implode(', ', array_map(fn (BackedEnum $case): string => self::caseName($case), $listed)),
            ]);
        };
    }

    /**
     * The cases of a `subjects` enum whose modelClass() doesn't name an existing Eloquent model, or
     * null when the value isn't a valid subjects enum. Worked out once per instance.
     *
     * @return list<TrackableSubject&BackedEnum>|null
     */
    private function brokenCases(mixed $subjects): ?array
    {
        if (! is_string($subjects)) {
            return null;
        }

        if (array_key_exists($subjects, $this->brokenCases)) {
            return $this->brokenCases[$subjects];
        }

        return $this->brokenCases[$subjects] = self::isSubjectsEnum($subjects)
            ? array_values(array_filter($subjects::cases(), fn (TrackableSubject $case): bool => ! self::namesAModel($case)))
            : null;
    }

    /**
     * Cheapest and most telling checks first; the reflection check, the only costly one, last.
     * There is no enum_exists() check: only an enum can implement BackedEnum, so the BackedEnum
     * check already proves the value is an enum.
     *
     * @phpstan-assert-if-true class-string<TrackableSubject&BackedEnum> $value
     */
    private static function isSubjectsEnum(string $value): bool
    {
        return is_subclass_of($value, TrackableSubject::class)
            && is_subclass_of($value, BackedEnum::class)
            && (string) (new ReflectionEnum($value))->getBackingType() === 'string';
    }

    /** A case as `Enum::Case`, for messages. */
    private static function caseName(BackedEnum $case): string
    {
        return class_basename($case).'::'.$case->name;
    }

    /**
     * Whether a subjects case's modelClass() returns an existing Eloquent model class. A case
     * whose modelClass() throws doesn't.
     */
    private static function namesAModel(TrackableSubject $case): bool
    {
        try {
            $class = $case->modelClass();
        } catch (Throwable) {
            return false;
        }

        return class_exists($class) && is_subclass_of($class, Model::class);
    }
}
