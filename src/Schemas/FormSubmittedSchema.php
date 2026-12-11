<?php

namespace Hdruk\EventAnalytics\Schemas;

use Hdruk\EventAnalytics\Rules\Identifier;

/**
 * Properties of the default forms.submitted event: the form's identifier, never its field values.
 */
class FormSubmittedSchema extends Schema
{
    /**
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    public function rules(): array
    {
        return [
            'form' => ['required', new Identifier],
        ];
    }
}
