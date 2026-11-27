<?php

namespace App\Webmail\Compose;

use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\User;

/**
 * Autocomplete for the recipient fields, built from the user's cached mail:
 * senders and recipients ranked by how often they appear.
 */
class ContactService
{
    private const SCAN_LIMIT = 3000;

    /** @return list<array{email: string, name: string}> */
    public function suggest(User $user, string $query, int $limit = 10): array
    {
        $accounts = MailAccount::where('user_id', $user->id)->pluck('email')->map(fn ($e) => strtolower($e))->all();
        $accountIds = MailAccount::where('user_id', $user->id)->pluck('id');
        $query = trim($query);

        $rows = MailMessage::whereIn('mail_account_id', $accountIds)
            ->when($query !== '', function ($q) use ($query) {
                $like = '%'.$query.'%';
                $q->where(fn ($w) => $w
                    ->where('from_email', 'like', $like)
                    ->orWhere('from_name', 'like', $like)
                    ->orWhere('to', 'like', $like)
                    ->orWhere('cc', 'like', $like));
            })
            ->orderByDesc('date')
            ->limit(self::SCAN_LIMIT)
            ->get(['from_email', 'from_name', 'to', 'cc']);

        $needle = mb_strtolower($query);
        $stats = [];
        $add = function (?string $email, ?string $name) use (&$stats, $accounts, $needle) {
            $email = strtolower(trim((string) $email));
            if ($email === '' || in_array($email, $accounts, true)) {
                return;
            }
            $name = trim((string) $name);
            if ($needle !== '' && ! str_contains($email, $needle) && ! str_contains(mb_strtolower($name), $needle)) {
                return;
            }
            $stats[$email] ??= ['email' => $email, 'name' => '', 'count' => 0];
            $stats[$email]['count']++;
            if ($stats[$email]['name'] === '' && $name !== '') {
                $stats[$email]['name'] = $name;
            }
        };

        foreach ($rows as $row) {
            $add($row->from_email, $row->from_name);
            foreach ([...($row->to ?? []), ...($row->cc ?? [])] as $address) {
                $add($address['email'] ?? null, $address['name'] ?? null);
            }
        }

        uasort($stats, fn ($a, $b) => [$b['count'], $a['email']] <=> [$a['count'], $b['email']]);

        return array_values(array_map(
            fn ($s) => ['email' => $s['email'], 'name' => $s['name']],
            array_slice($stats, 0, $limit),
        ));
    }
}
