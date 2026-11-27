<?php

namespace App\Webmail\Compose;

use App\Webmail\Actions\ApiException;
use App\Webmail\Data\MessageContent;
use DateTimeImmutable;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\InvalidArgumentException as MimeInvalidArgument;

/**
 * Builds the RFC 5322 / MIME message. The Message-ID and Date are set
 * explicitly: Symfony would otherwise generate fresh ones every time the
 * headers are prepared, and the copy stored in "Sent" must be byte-identical
 * to what went out.
 */
class MessageBuilder
{
    /**
     * @param  list<array{name: string, type: string, data: string}>  $forwarded  original attachments to re-attach
     *
     * @throws ApiException
     */
    public function build(ComposeData $data, ?MessageContent $original = null, array $forwarded = []): Email
    {
        $account = $data->account;
        $this->assertNoLineBreaks($data->subject, 'El asunto');

        $to = $this->addresses($data->to);
        $cc = $this->addresses($data->cc);
        $bcc = $this->addresses($data->bcc);

        if ($data->mode === 'reply_all') {
            $own = strtolower($account->email);
            $drop = fn (Address $a) => strtolower($a->getAddress()) !== $own;
            $to = array_values(array_filter($to, $drop));
            $cc = array_values(array_filter($cc, $drop));
            $bcc = array_values(array_filter($bcc, $drop));
        }

        [$cc, $bcc] = [$this->without($cc, $to), $this->without($bcc, [...$to, ...$cc])];

        $email = (new Email)
            ->from(new Address($account->email, $this->cleanName($account->name)))
            ->subject($this->subject($data, $original))
            ->date(new DateTimeImmutable);

        if ($to !== []) {
            $email->to(...$to);
        }
        if ($cc !== []) {
            $email->cc(...$cc);
        }
        if ($bcc !== []) {
            $email->bcc(...$bcc);
        }

        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', Str::uuid()->toString().'@'.$this->domain($account->email));
        $this->threadHeaders($email, $data);

        [$html, $text] = $this->bodies($data, $original);
        $email->html($html)->text($text);

        $this->attach($email, $data, $forwarded);

        return $email;
    }

    /** "Re: " / "Fwd: " without stacking prefixes. */
    private function subject(ComposeData $data, ?MessageContent $original): string
    {
        $subject = trim($data->subject);
        if ($subject === '' && $data->source) {
            $subject = trim($data->source->subject);
        }

        if ($data->isReply() && ! preg_match('/^\s*(re|rv|aw|sv)\s*:/i', $subject)) {
            return 'Re: '.$subject;
        }

        if ($data->isForward() && ! preg_match('/^\s*(fwd?|rv|tr)\s*:/i', $subject)) {
            return 'Fwd: '.$subject;
        }

        return $subject;
    }

    private function threadHeaders(Email $email, ComposeData $data): void
    {
        if (! $data->isReply() || ! $data->source->message_id) {
            return;
        }

        $parent = $data->source->message_id;
        $refs = array_values(array_unique([...($data->source->references ?? []), $parent]));
        $refs = count($refs) > 20 ? [$refs[0], ...array_slice($refs, -19)] : $refs; // keep the root + the latest

        $headers = $email->getHeaders();
        try {
            $headers->addIdHeader('In-Reply-To', $parent);
            $headers->addIdHeader('References', $refs);
        } catch (MimeInvalidArgument) {
            // A malformed id from a foreign message must not block the reply.
            $headers->remove('In-Reply-To');
            $headers->remove('References');
        }
    }

    /** @return array{0: string, 1: string} html, plain text */
    private function bodies(ComposeData $data, ?MessageContent $original): array
    {
        $html = $data->html;
        $text = HtmlText::toText($data->html);

        if ($original === null || ! $data->includeQuote || ! ($data->isReply() || $data->isForward())) {
            return [$html, $text];
        }

        $from = $original->summary->from;
        $who = $from ? trim(($from->name !== '' ? $from->name.' ' : '').'<'.$from->email.'>') : 'el remitente';
        $date = $original->summary->date?->locale('es')->isoFormat('D MMM YYYY, HH:mm') ?? '';
        $originalHtml = $original->html !== null && $original->html !== ''
            ? HtmlText::sanitize($original->html)
            : nl2br(e($original->text ?? ''));
        $originalText = $original->text !== null && trim($original->text) !== ''
            ? trim($original->text)
            : HtmlText::toText($originalHtml);

        if ($data->isForward()) {
            $s = $original->summary;
            $meta = [
                'De' => $who,
                'Fecha' => $date,
                'Asunto' => $s->subject,
                'Para' => implode(', ', array_map(fn ($a) => $a->email, $s->to)),
            ];
            $metaHtml = '';
            $metaText = "---------- Mensaje reenviado ----------\n";
            foreach ($meta as $label => $value) {
                $metaHtml .= '<b>'.$label.':</b> '.e($value).'<br>';
                $metaText .= "{$label}: {$value}\n";
            }

            $html .= '<br><div class="mail_forward">---------- Mensaje reenviado ----------<br>'
                .$metaHtml.'<br>'.$originalHtml.'</div>';
            $text .= "\n\n".$metaText."\n".$originalText;

            return [$html, $text];
        }

        $intro = "El {$date}, {$who} escribió:";
        $html .= '<br><div class="mail_quote">'.e($intro).'<br>'
            .'<blockquote style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">'
            .$originalHtml.'</blockquote></div>';
        $text .= "\n\n{$intro}\n".HtmlText::prefixQuote($originalText);

        return [$html, $text];
    }

    /** @param list<array{name: string, type: string, data: string}> $forwarded */
    private function attach(Email $email, ComposeData $data, array $forwarded): void
    {
        $total = 0;
        $limit = (int) config('webmail.compose.max_attachments_mb', 25) * 1024 * 1024;

        foreach ($data->uploads as $file) {
            $bytes = file_get_contents($file->getRealPath());
            $total += strlen((string) $bytes);
            $email->attach((string) $bytes, $this->fileName($file->getClientOriginalName()), $file->getMimeType() ?: 'application/octet-stream');
        }

        foreach ($forwarded as $att) {
            $total += strlen($att['data']);
            $email->attach($att['data'], $this->fileName($att['name']), $att['type'] ?: 'application/octet-stream');
        }

        if ($total > $limit) {
            throw ApiException::rejected('Los adjuntos superan el tamaño máximo permitido ('.config('webmail.compose.max_attachments_mb', 25).' MB).');
        }
    }

    /**
     * @param  list<string>  $raw
     * @return list<Address>
     */
    private function addresses(array $raw): array
    {
        $out = [];
        foreach ($raw as $item) {
            $this->assertNoLineBreaks($item, 'Las direcciones');
            try {
                $address = Address::create($item);
            } catch (\InvalidArgumentException) {
                throw ApiException::rejected("Dirección de correo no válida: {$item}");
            }
            $out[strtolower($address->getAddress())] ??= $address;
        }

        return array_values($out);
    }

    /**
     * @param  list<Address>  $list
     * @param  list<Address>  $exclude
     * @return list<Address>
     */
    private function without(array $list, array $exclude): array
    {
        $seen = array_map(fn (Address $a) => strtolower($a->getAddress()), $exclude);

        return array_values(array_filter($list, fn (Address $a) => ! in_array(strtolower($a->getAddress()), $seen, true)));
    }

    private function assertNoLineBreaks(string $value, string $what): void
    {
        if (preg_match('/[\r\n\0]/', $value)) {
            throw ApiException::rejected("{$what} no pueden contener saltos de línea.");
        }
    }

    private function cleanName(string $name): string
    {
        return trim(preg_replace('/[\r\n\0]+/', ' ', $name) ?? '');
    }

    private function fileName(string $name): string
    {
        $name = trim(preg_replace('/[\r\n\0\/\\\\]+/', '_', $name) ?? '');

        return $name === '' ? 'adjunto' : $name;
    }

    private function domain(string $email): string
    {
        $domain = substr(strrchr($email, '@') ?: '@localhost', 1);

        return preg_replace('/[^A-Za-z0-9.\-]/', '', $domain) ?: 'localhost';
    }
}
