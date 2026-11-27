<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'Usuarios';

    protected static ?string $modelLabel = 'Usuario';

    protected static ?string $pluralModelLabel = 'Usuarios';

    protected static ?int $navigationSort = 5;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Cuenta')
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nombre')
                        ->required()
                        ->maxLength(255),

                    Forms\Components\TextInput::make('email')
                        ->label('Email')
                        ->email()
                        ->required()
                        ->maxLength(255)
                        ->unique(ignoreRecord: true),

                    Forms\Components\TextInput::make('password')
                        ->label('Contraseña')
                        ->password()
                        ->revealable()
                        ->minLength(8)
                        ->required()
                        ->visibleOn('create'),

                    Forms\Components\Toggle::make('is_active')
                        ->label('Activo')
                        ->default(true)
                        ->helperText('Un usuario inactivo no puede entrar ni al webmail ni al panel.'),

                    Forms\Components\Select::make('roles')
                        ->label('Roles')
                        ->relationship('roles', 'name')
                        ->multiple()
                        ->preload()
                        ->helperText('Sin rol: usuario de correo (solo /mail). admin / super_admin: acceso a /admin.'),
                ])
                ->columns(2),

            Forms\Components\Section::make('Cuentas del webmail')
                ->description('Solo lectura. Las credenciales nunca se muestran.')
                ->schema([
                    Forms\Components\Placeholder::make('mail_accounts')
                        ->label('')
                        ->content(function (?User $record): HtmlString|string {
                            if (! $record) {
                                return '-';
                            }
                            $accounts = $record->mailAccounts()->get(['name', 'email']);
                            if ($accounts->isEmpty()) {
                                return 'Ninguna cuenta conectada.';
                            }

                            return new HtmlString(
                                '<strong>'.$accounts->count().'</strong><ul>'
                                .$accounts->map(fn ($a) => '<li>'.e($a->name).' &lt;'.e($a->email).'&gt;</li>')->implode('')
                                .'</ul>'
                            );
                        }),
                ])
                ->visibleOn('edit'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('roles')->withCount('mailAccounts'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nombre')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('email')->label('Email')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('roles.name')->label('Roles')->badge()->placeholder('usuario de correo'),
                Tables\Columns\TextColumn::make('mail_accounts_count')->label('Cuentas webmail')->sortable(),
                Tables\Columns\IconColumn::make('is_active')->label('Activo')->boolean(),
                Tables\Columns\TextColumn::make('created_at')->label('Creado')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
                Tables\Actions\Action::make('reset_password')
                    ->label('Resetear contraseña')
                    ->icon('heroicon-o-key')
                    ->form([
                        Forms\Components\TextInput::make('password')
                            ->label('Nueva contraseña')
                            ->password()
                            ->revealable()
                            ->required()
                            ->minLength(8)
                            ->confirmed(),
                        Forms\Components\TextInput::make('password_confirmation')
                            ->label('Repetir contraseña')
                            ->password()
                            ->required(),
                    ])
                    ->action(function (User $record, array $data) {
                        $record->update(['password' => $data['password']]); // hashed by the model cast
                        Notification::make()->title('Contraseña actualizada')->success()->send();
                    }),

                Tables\Actions\Action::make('deactivate')
                    ->label('Desactivar')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (User $record) => $record->is_active)
                    ->action(function (User $record) {
                        if ($record->is(auth()->user())) {
                            Notification::make()->title('No puedes desactivarte a ti mismo')->danger()->send();

                            return;
                        }
                        $record->update(['is_active' => false]);
                        Notification::make()->title('Usuario desactivado')->warning()->send();
                    }),

                Tables\Actions\Action::make('activate')
                    ->label('Activar')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (User $record) => ! $record->is_active)
                    ->action(fn (User $record) => $record->update(['is_active' => true])),

                Tables\Actions\EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
