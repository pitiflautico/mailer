<?php

namespace App\Http\Requests\Webmail;

/** Same fields as SendRequest, but a draft may be incomplete (no recipients yet). */
class DraftRequest extends SendRequest
{
    protected function requiresRecipients(): bool
    {
        return false;
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['mode'] = ['nullable', 'in:new,reply,reply_all,forward'];
        $rules['source_message_id'] = ['nullable', 'integer'];

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if (! $this->filled('mode')) {
            $this->merge(['mode' => 'new']);
        }
    }
}
