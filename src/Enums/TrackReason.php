<?php

namespace Hdruk\EventAnalytics\Enums;

/**
 * Why a tracking call was skipped or failed, held by TrackResult. Logs use the backing value.
 */
enum TrackReason: string
{
    /** Skipped: tracking is switched off globally, or Spatie's logging is (by config or at runtime). */
    case DisabledGlobally = 'disabled_globally';

    /** Skipped: the tracking gate or the settings driver threw an error. */
    case GateError = 'gate_error';

    /** Skipped: the event is switched off. */
    case DisabledEvent = 'disabled_event';

    /** Failed: the event isn't registered. */
    case UnknownEvent = 'unknown_event';

    /** Failed: the properties failed the event's schema or exceeded the size limit. */
    case InvalidProperties = 'invalid_properties';

    /** Failed: a verb method was given a subject that doesn't match its log name. */
    case InvalidSubject = 'invalid_subject';

    /** Failed: the row couldn't be written. */
    case WriteError = 'write_error';

    /**
     * The status a result with this reason has: Skipped when a switch or driver stopped the call,
     * Failed when the call itself went wrong.
     */
    public function status(): TrackStatus
    {
        return match ($this) {
            self::DisabledGlobally, self::GateError, self::DisabledEvent => TrackStatus::Skipped,
            self::UnknownEvent, self::InvalidProperties, self::InvalidSubject, self::WriteError => TrackStatus::Failed,
        };
    }
}
