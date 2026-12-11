<?php

namespace Hdruk\EventAnalytics\Export;

use BackedEnum;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use JsonException;
use stdClass;
use Throwable;

/**
 * The exported events: the interaction events that are enabled, which are exactly the events that
 * may be sent over HTTP. The schema route answers with payload(), and the export command prints it.
 */
final class SchemaExporter
{
    /** How the payload is encoded: for its version, and by the schema route and the export command. */
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(
        private readonly EventRegistry $registry,
        private readonly EventSettingsRepository $settings,
        private readonly RulesToJsonSchema $converter,
    ) {}

    /**
     * The exported events, in config order, each with its names, whether it needs a signed-in
     * user, the backing values of its subject types and its properties' JSON Schema; and their
     * version, the SHA-256 of the events encoded with JSON_FLAGS, for clients to tell when to
     * refresh. With no exported events, `events` is an empty object, never an empty list.
     *
     * @return array{version: non-empty-string, events: non-empty-array<string, array<string, mixed>>|stdClass}
     *
     * @throws InvalidConfigException
     * @throws TrackingFailedException when the settings repository fails
     * @throws JsonException
     */
    public function payload(): array
    {
        $exported = array_filter($this->registry->forChannel(Channel::Interaction), $this->eventShouldBeExported(...));
        $events = $exported === [] ? new stdClass : array_map($this->exportedEvent(...), $exported);

        return [
            'version' => hash('sha256', json_encode($events, self::JSON_FLAGS | JSON_THROW_ON_ERROR)),
            'events' => $events,
        ];
    }

    /**
     * Whether the event should be exported, and so may be sent over HTTP: an interaction event
     * that is enabled (the settings repository's override if it has one, otherwise the config's
     * value).
     *
     * @throws TrackingFailedException when the settings repository fails
     */
    public function eventShouldBeExported(EventDefinition $definition): bool
    {
        if ($definition->channel !== Channel::Interaction) {
            return false;
        }

        try {
            return $this->settings->get($definition->key)->enabledFor($definition);
        } catch (Throwable $e) {
            throw new TrackingFailedException($definition->key, TrackStatus::Skipped, TrackReason::GateError, $e::class);
        }
    }

    /**
     * @return array{log_name: string, event: string, requires_auth: bool, subject_types: list<int|string>, properties: array<string, mixed>}
     */
    private function exportedEvent(EventDefinition $definition): array
    {
        return [
            'log_name' => $definition->logName,
            'event' => $definition->event,
            'requires_auth' => $definition->requiresAuth,
            'subject_types' => array_map(fn (BackedEnum $case): int|string => $case->value, $definition->subjectTypes),
            'properties' => $this->converter->convert(app($definition->schema)->rules()),
        ];
    }
}
