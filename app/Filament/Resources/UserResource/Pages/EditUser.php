<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Spatie\Permission\Models\Role;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /**
     * An admin must not lock themselves out: they cannot deactivate their own
     * account nor drop their last panel role. Enforced server-side here (the
     * form state is user input), not just by hiding controls.
     */
    protected function beforeSave(): void
    {
        if (! $this->getRecord()->is(auth()->user())) {
            return;
        }

        $roleIds = array_filter((array) ($this->data['roles'] ?? []));
        $keepsPanelRole = Role::whereIn('id', $roleIds)->whereIn('name', User::PANEL_ROLES)->exists();

        if (! $keepsPanelRole || ! ($this->data['is_active'] ?? false)) {
            Notification::make()
                ->title('No puedes quitarte el rol de administrador ni desactivarte a ti mismo')
                ->danger()
                ->send();

            $this->halt();
        }
    }
}
