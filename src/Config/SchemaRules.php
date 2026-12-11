<?php

namespace Hdruk\EventAnalytics\Config;

use Hdruk\EventAnalytics\Config\ConfigMessages as Message;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Export\RulesToJsonSchema;
use Hdruk\EventAnalytics\Schemas\Schema;
use Illuminate\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * The checks on each event's schema: building its rules, and, for an interaction event, keeping
 * them within the exportable rule subset.
 *
 * Keep one instance for the validator's lifetime: it registers its query listener once, so each
 * query is counted once.
 *
 * @internal
 */
final class SchemaRules
{
    /** Whether the query listener is registered. */
    private bool $listeningForQueries = false;

    /**
     * Queries run since the last schema's rules() started building. Reset just before each build
     * and read just after it, so only the queries made while building count.
     */
    private int $queries = 0;

    /**
     * Builds the event's schema rules, as config validation must. Whatever the channel, a schema
     * whose rules() throws, or queries the database while building its rules, is a problem (see
     * buildRules()). An interaction event's rules must then also stay within the exportable rule
     * subset. Server schemas may use any rule, including rules that query when they validate a
     * value, such as `exists:`. An invalid schema class is already a problem, so it gets no check
     * here.
     *
     * @param  array<array-key, mixed>  $entry  the event's config entry
     * @return list<non-empty-string>
     */
    public function problems(string $event, array $entry): array
    {
        $schema = $entry['schema'] ?? null;
        if (! is_string($schema) || ! is_subclass_of($schema, Schema::class)) {
            return [];
        }

        // Outside the try: a failure to listen is the environment's, not the schema's.
        $this->listenForQueries();

        try {
            $rules = $this->buildRules($schema);
        } catch (Throwable $e) {
            // The exception's class only: its message could hold anything.
            return [Message::format(Message::SCHEMA_RULES_THREW, ['event' => $event, 'exception' => $e::class])];
        }

        if ($this->queries > 0) {
            return [Message::format(Message::SCHEMA_RULES_QUERIED, ['event' => $event, 'count' => $this->queries])];
        }

        // A server schema may use any Laravel rule; an interaction schema must stay within the
        // exportable rule subset.
        if (($entry['channel'] ?? Channel::Server) !== Channel::Interaction) {
            return [];
        }

        // A problem with the property as a whole names no rule.
        return array_map(fn (array $problem): string => $problem['rule'] === null
            ? Message::format(Message::SCHEMA_PROPERTY, ['event' => $event, 'property' => $problem['property'], 'reason' => $problem['reason']])
            : Message::format(Message::SCHEMA_RULE, ['event' => $event, 'property' => $problem['property'], 'rule' => $problem['rule'], 'reason' => $problem['reason']]),
            (new RulesToJsonSchema)->problems($rules));
    }

    /**
     * Builds a schema's rules, counting the database queries rules() makes while it runs.
     *
     * This enforces the rule that building the rules runs no database queries. Without it the
     * rule would only be a convention. Why the rule matters is in
     * docs/CONVENTIONS/adding-or-changing-events.md ("Why rules() must not query"); don't remove
     * the check without changing that decision there.
     *
     * @param  class-string<Schema>  $schema
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    private function buildRules(string $schema): array
    {
        $this->queries = 0;

        return Container::getInstance()->make($schema)->rules();
    }

    /**
     * Registers the listener that counts queries: once per instance, so each query counts once.
     * It counts every query, but only the count across a schema's rules() is read (see
     * buildRules()).
     */
    private function listenForQueries(): void
    {
        if ($this->listeningForQueries) {
            return;
        }

        Event::listen(QueryExecuted::class, function (): void {
            $this->queries++;
        });
        $this->listeningForQueries = true;
    }
}
