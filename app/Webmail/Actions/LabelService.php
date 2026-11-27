<?php

namespace App\Webmail\Actions;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Webmail\Data\FolderRole;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailConnector;

/** Labels are plain IMAP folders without a role. */
class LabelService
{
    public function __construct(private readonly MailConnector $connector) {}

    public function create(MailAccount $account, string $name): MailFolder
    {
        $name = $this->validName($account, $name);
        $this->assertFree($account, $name);

        try {
            $this->connector->store($account)->createFolder($name);
        } catch (ConnectionFailed $e) {
            throw ApiException::remote($e);
        }

        return $account->folders()->create([
            'path' => $name,
            'name' => $name,
            'delimiter' => $this->delimiter($account),
            'role' => null,
        ]);
    }

    public function rename(MailFolder $folder, string $name): MailFolder
    {
        $this->assertLabel($folder);
        $account = $folder->account;
        $name = $this->validName($account, $name);

        if ($name === $folder->path) {
            return $folder;
        }

        $this->assertFree($account, $name);

        try {
            $this->connector->store($account)->renameFolder($folder->path, $name);
        } catch (ConnectionFailed $e) {
            throw ApiException::remote($e);
        }

        $folder->update(['path' => $name, 'name' => $name]);

        return $folder;
    }

    public function delete(MailFolder $folder): void
    {
        $this->assertLabel($folder);

        try {
            $this->connector->store($folder->account)->deleteFolder($folder->path);
        } catch (ConnectionFailed $e) {
            throw ApiException::remote($e);
        }

        $folder->delete(); // cached messages cascade
    }

    private function assertLabel(MailFolder $folder): void
    {
        if (! $folder->isLabel()) {
            throw ApiException::rejected('Las carpetas del sistema no se pueden modificar.');
        }
    }

    private function assertFree(MailAccount $account, string $name): void
    {
        if ($account->folders()->whereRaw('lower(path) = ?', [mb_strtolower($name)])->exists()) {
            throw ApiException::rejected('Ya existe una etiqueta o carpeta con ese nombre.');
        }

        if (FolderRole::guessFromName($name) !== null) {
            throw ApiException::rejected('Ese nombre está reservado para una carpeta del sistema.');
        }
    }

    private function validName(MailAccount $account, string $name): string
    {
        $name = trim($name);
        $delimiter = $this->delimiter($account);

        if ($name === '' || mb_strlen($name) > 100) {
            throw ApiException::rejected('El nombre de la etiqueta debe tener entre 1 y 100 caracteres.');
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\%*]/', $name) || str_contains($name, '/') || str_contains($name, $delimiter)) {
            throw ApiException::rejected("El nombre de la etiqueta no puede contener «{$delimiter}», «/», «\\», «%», «*» ni caracteres de control.");
        }

        return $name;
    }

    private function delimiter(MailAccount $account): string
    {
        return $account->folders()->whereNotNull('delimiter')->value('delimiter') ?: '/';
    }
}
