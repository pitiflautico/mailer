<?php

namespace App\Http\Requests\Webmail;

use App\Webmail\Actions\MessageActionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // ownership is enforced per id by Ownership
    }

    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'min:1'],
            'action' => ['required', Rule::in(MessageActionService::ACTIONS)],
            'target_folder_id' => [
                Rule::requiredIf(fn () => in_array($this->input('action'), ['move', 'label', 'unlabel'], true)),
                'nullable', 'integer', 'min:1',
            ],
        ];
    }
}
