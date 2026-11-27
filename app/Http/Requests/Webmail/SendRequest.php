<?php

namespace App\Http\Requests\Webmail;

use App\Models\MailMessage;
use App\Webmail\Actions\Ownership;
use App\Webmail\Compose\ComposeData;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Symfony\Component\Mime\Address;

class SendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // account/message ownership is checked in toComposeData()
    }

    protected function requiresRecipients(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['to', 'cc', 'bcc'] as $field) {
            $value = $this->input($field);
            $merge[$field] = $value === null || $value === '' ? [] : (array) $value;
        }
        if ($this->has('include_quote')) {
            $merge['include_quote'] = filter_var($this->input('include_quote'), FILTER_VALIDATE_BOOLEAN);
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        $maxKb = (int) config('webmail.compose.max_attachments_mb', 25) * 1024;
        $noLineBreaks = 'not_regex:/[\r\n]/';

        return [
            'account_id' => ['required', 'integer'],
            'mode' => ['required', Rule::in(['new', 'reply', 'reply_all', 'forward'])],
            'source_message_id' => [Rule::requiredIf(fn () => $this->input('mode') !== 'new' && $this->input('mode') !== null), 'nullable', 'integer'],
            'draft_id' => ['nullable', 'integer'],
            'to' => ['array'],
            'cc' => ['array'],
            'bcc' => ['array'],
            'to.*' => ['string', 'max:400', $noLineBreaks],
            'cc.*' => ['string', 'max:400', $noLineBreaks],
            'bcc.*' => ['string', 'max:400', $noLineBreaks],
            'subject' => ['nullable', 'string', 'max:998', $noLineBreaks],
            'html' => ['nullable', 'string', 'max:2000000'],
            'include_quote' => ['boolean'],
            'attachments' => ['array', 'max:50'],
            'attachments.*' => ['file', "max:{$maxKb}"],
        ];
    }

    public function messages(): array
    {
        return [
            '*.not_regex' => 'No se permiten saltos de línea en este campo.',
            'attachments.*.max' => 'Un adjunto supera el tamaño máximo permitido.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $all = [...$this->input('to', []), ...$this->input('cc', []), ...$this->input('bcc', [])];

            if ($this->requiresRecipients() && $all === []) {
                $validator->errors()->add('to', 'Añade al menos un destinatario.');
            }

            $max = (int) config('webmail.compose.max_recipients', 100);
            if (count($all) > $max) {
                $validator->errors()->add('to', "Máximo {$max} destinatarios por mensaje.");
            }

            foreach (['to', 'cc', 'bcc'] as $field) {
                foreach ($this->input($field, []) as $i => $value) {
                    try {
                        Address::create($value);
                    } catch (\InvalidArgumentException) {
                        $validator->errors()->add("{$field}.{$i}", "Dirección no válida: {$value}");
                    }
                }
            }

            $total = array_sum(array_map(fn ($f) => $f->getSize(), $this->file('attachments', [])));
            $limitMb = (int) config('webmail.compose.max_attachments_mb', 25);
            if ($total > $limitMb * 1024 * 1024) {
                $validator->errors()->add('attachments', "Los adjuntos superan {$limitMb} MB en total.");
            }
        }];
    }

    /** Resolves ownership (404 when the account/message is not the user's) and returns the typed input. */
    public function toComposeData(Ownership $ownership): ComposeData
    {
        $user = $this->user();
        $account = $ownership->account($user, (int) $this->input('account_id'));

        $source = null;
        if ($this->input('source_message_id')) {
            $source = $ownership->message($user, (int) $this->input('source_message_id'));
            abort_if($source->mail_account_id !== $account->id, 422, 'El mensaje original pertenece a otra cuenta.');
        }

        /** @var list<\Illuminate\Http\UploadedFile> $uploads */
        $uploads = array_values($this->file('attachments', []));

        return new ComposeData(
            account: $account,
            mode: (string) $this->input('mode'),
            to: array_values($this->input('to', [])),
            cc: array_values($this->input('cc', [])),
            bcc: array_values($this->input('bcc', [])),
            subject: (string) $this->input('subject', ''),
            html: (string) $this->input('html', ''),
            source: $source,
            uploads: $uploads,
            includeQuote: $this->boolean('include_quote', true),
            draftId: $this->filled('draft_id') ? (int) $this->input('draft_id') : null,
        );
    }
}
