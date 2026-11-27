<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MailboxResource\Pages;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Services\Quota\QuotaReadException;
use App\Services\Quota\QuotaSynchronizer;
use App\Services\WarmupService;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailcoreAccountLinker;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class MailboxResource extends Resource
{
    protected static ?string $model = Mailbox::class;

    protected static ?string $navigationIcon = 'heroicon-o-inbox';

    protected static ?string $navigationLabel = 'Buzones';

    protected static ?string $modelLabel = 'Buzón';

    protected static ?string $pluralModelLabel = 'Buzones';

    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Información del Buzón')
                    ->schema([
                        Forms\Components\Select::make('domain_id')
                            ->label('Dominio')
                            ->options(Domain::where('is_active', true)->pluck('name', 'id'))
                            ->required()
                            ->searchable()
                            ->reactive()
                            ->afterStateUpdated(fn ($state, callable $set, $get) => $set('email', $get('local_part') ? $get('local_part').'@'.Domain::find($state)?->name : '')
                            ),

                        Forms\Components\TextInput::make('local_part')
                            ->label('Usuario')
                            ->required()
                            ->placeholder('noreply, info, contacto, etc.')
                            ->maxLength(255)
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, $get) {
                                $domain = Domain::find($get('domain_id'));
                                if ($domain) {
                                    $set('email', $state.'@'.$domain->name);
                                }
                            })
                            ->helperText('Parte local del email (antes del @)'),

                        Forms\Components\TextInput::make('email')
                            ->label('Email Completo')
                            ->disabled()
                            ->dehydrated(true),

                        Forms\Components\TextInput::make('password')
                            ->label('Contraseña SMTP')
                            ->password()
                            ->required(fn ($record) => $record === null)
                            ->dehydrated(fn ($state) => filled($state))
                            ->helperText('Deje vacío para mantener la contraseña actual')
                            ->revealable()
                            ->minLength(8),
                    ])
                    ->columns(2),

                Forms\Components\Section::make('Configuración SMTP para Transaccional')
                    ->schema([
                        Forms\Components\Placeholder::make('smtp_server')
                            ->label('Servidor SMTP')
                            ->content(fn () => config('mailcore.hostname', 'mail.tudominio.com'))
                            ->helperText('Host para configurar en tu aplicación'),

                        Forms\Components\Placeholder::make('smtp_ports')
                            ->label('Puertos disponibles')
                            ->content('587 (STARTTLS) | 465 (SSL/TLS) | 25 (sin cifrado)')
                            ->helperText('Recomendado: Puerto 587 con STARTTLS'),

                        Forms\Components\Placeholder::make('smtp_user')
                            ->label('Usuario SMTP')
                            ->content(fn ($record) => $record?->email ?? '-')
                            ->helperText('Usa el email completo como usuario'),

                        Forms\Components\Placeholder::make('smtp_password_info')
                            ->label('Contraseña SMTP')
                            ->content('Usa la contraseña que configuraste para este buzón')
                            ->helperText('Si la olvidaste, cámbiala con el botón "Cambiar Contraseña"'),

                        Forms\Components\Placeholder::make('smtp_encryption')
                            ->label('Cifrado')
                            ->content('TLS (recomendado) o SSL')
                            ->helperText('MAIL_ENCRYPTION=tls en Laravel'),

                        Forms\Components\View::make('filament.components.smtp-config-code')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->collapsed()
                    ->visible(fn ($record) => $record !== null)
                    ->description('Usa estos datos para configurar el envío de emails transaccionales desde tu aplicación'),

                Forms\Components\Section::make('Configuración')
                    ->schema([
                        Forms\Components\TextInput::make('quota_mb')
                            ->label('Cuota (MB)')
                            ->numeric()
                            ->default(1024)
                            ->required()
                            ->minValue(0)
                            ->maxValue(config('mailcore.max_quota_mb', 10240)),

                        Forms\Components\TextInput::make('daily_send_limit')
                            ->label('Límite Diario de Envíos')
                            ->numeric()
                            ->default(1000)
                            ->required()
                            ->minValue(0),

                        Forms\Components\Toggle::make('is_active')
                            ->label('Activo')
                            ->default(true),

                        Forms\Components\Toggle::make('can_send')
                            ->label('Puede Enviar')
                            ->default(true),

                        Forms\Components\Toggle::make('can_receive')
                            ->label('Puede Recibir')
                            ->default(true),

                        Forms\Components\Toggle::make('webmail_access')
                            ->label('Acceso webmail (PiT)')
                            ->helperText('El dueño entra en /mail con este correo y la contraseña del buzón.')
                            ->default(false),
                    ])
                    ->columns(3),

                Forms\Components\Section::make('Notas')
                    ->schema([
                        Forms\Components\Textarea::make('notes')
                            ->label('Notas')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->collapsed(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->copyable(),

                Tables\Columns\TextColumn::make('domain.name')
                    ->label('Dominio')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('quota_mb')
                    ->label('Cuota')
                    ->html()
                    ->formatStateUsing(function (Mailbox $record): string {
                        $pct = min(100, $record->getQuotaUsagePercentage());
                        $color = match (true) {
                            $pct > 90 => '#dc2626',
                            $pct > 75 => '#d97706',
                            default => '#16a34a',
                        };
                        $label = e("{$record->used_mb} / {$record->quota_mb} MB ({$pct}%)");

                        return '<div style="min-width:9rem">'
                            .'<div style="height:6px;border-radius:3px;background:#e5e7eb;overflow:hidden">'
                            ."<div style=\"height:100%;width:{$pct}%;background:{$color}\"></div></div>"
                            ."<div style=\"font-size:.75rem;margin-top:2px\">{$label}</div></div>";
                    }),

                Tables\Columns\TextColumn::make('daily_send_count')
                    ->label('Envíos Hoy')
                    ->formatStateUsing(fn ($record) => $record->daily_send_count.' / '.$record->daily_send_limit
                    )
                    ->badge()
                    ->color('info'),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Activo')
                    ->boolean(),

                Tables\Columns\ToggleColumn::make('webmail_access')
                    ->label('Webmail')
                    ->tooltip('Permitir entrar en el webmail PiT con este buzón'),

                Tables\Columns\IconColumn::make('can_send')
                    ->label('Enviar')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\IconColumn::make('can_receive')
                    ->label('Recibir')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('warmup_status')
                    ->label('Warmup')
                    ->state(function (Mailbox $record): string {
                        $schedule = $record->warmupSchedules()->latest()->first();
                        if (! $schedule) {
                            return 'Sin warmup';
                        }
                        if ($schedule->status === 'active') {
                            return "Día {$schedule->day}/{$schedule->target_day} ({$schedule->emails_sent_today}/{$schedule->emails_target_today})";
                        }
                        if ($schedule->status === 'completed') {
                            return '✓ Completado';
                        }

                        return ucfirst($schedule->status);
                    })
                    ->badge()
                    ->color(function (Mailbox $record): string {
                        $schedule = $record->warmupSchedules()->latest()->first();
                        if (! $schedule) {
                            return 'gray';
                        }

                        return match ($schedule->status) {
                            'active' => 'warning',
                            'completed' => 'success',
                            'paused' => 'danger',
                            default => 'gray',
                        };
                    }),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Creado')
                    ->dateTime('d/m/Y')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('domain')
                    ->relationship('domain', 'name')
                    ->label('Dominio'),

                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Activo'),

                Tables\Filters\TernaryFilter::make('can_send')
                    ->label('Puede Enviar'),

                Tables\Filters\TernaryFilter::make('webmail_access')
                    ->label('Acceso webmail'),
            ])
            ->actions([
                Tables\Actions\Action::make('open_in_webmail')
                    ->label('Abrir en webmail')
                    ->icon('heroicon-o-envelope-open')
                    ->color('primary')
                    ->action(function (Mailbox $record) {
                        try {
                            $account = app(MailcoreAccountLinker::class)->link(auth()->user(), $record);
                        } catch (ConnectionFailed $e) {
                            Notification::make()->title('No se pudo abrir el buzón')->body($e->getMessage())->danger()->send();

                            return null;
                        }

                        return redirect()->to('/mail?account='.$account->id);
                    }),
                Tables\Actions\Action::make('reset_password')
                    ->label('Cambiar Contraseña')
                    ->icon('heroicon-o-key')
                    ->form([
                        Forms\Components\TextInput::make('new_password')
                            ->label('Nueva Contraseña')
                            ->password()
                            ->required()
                            ->minLength(8)
                            ->revealable(),
                    ])
                    ->action(function (Mailbox $record, array $data) {
                        $record->update([
                            'password' => $data['new_password'],
                        ]);

                        Notification::make()
                            ->title('Contraseña actualizada')
                            ->body("Se ha cambiado la contraseña de {$record->email}")
                            ->success()
                            ->send();
                    }),

                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('start_warmup')
                        ->label('Iniciar Warmup')
                        ->icon('heroicon-o-fire')
                        ->color('warning')
                        ->visible(fn (Mailbox $record) => ! $record->warmupSchedules()->whereIn('status', ['active'])->exists())
                        ->form([
                            Forms\Components\TextInput::make('days')
                                ->label('Duración (días)')
                                ->numeric()
                                ->default(30)
                                ->minValue(7)
                                ->maxValue(90)
                                ->required(),
                        ])
                        ->action(function (Mailbox $record, array $data) {
                            app(WarmupService::class)->startWarmup($record, $data['days']);
                            Notification::make()
                                ->title('Warmup iniciado')
                                ->body("Se ha iniciado el warmup de {$data['days']} días para {$record->email}")
                                ->success()
                                ->send();
                        }),

                    Tables\Actions\Action::make('pause_warmup')
                        ->label('Pausar Warmup')
                        ->icon('heroicon-o-pause')
                        ->color('danger')
                        ->visible(fn (Mailbox $record) => $record->warmupSchedules()->where('status', 'active')->exists())
                        ->requiresConfirmation()
                        ->action(function (Mailbox $record) {
                            $record->warmupSchedules()->where('status', 'active')->update(['status' => 'paused']);
                            Notification::make()
                                ->title('Warmup pausado')
                                ->body("Se ha pausado el warmup para {$record->email}")
                                ->warning()
                                ->send();
                        }),

                    Tables\Actions\Action::make('resume_warmup')
                        ->label('Reanudar Warmup')
                        ->icon('heroicon-o-play')
                        ->color('success')
                        ->visible(fn (Mailbox $record) => $record->warmupSchedules()->where('status', 'paused')->exists())
                        ->requiresConfirmation()
                        ->action(function (Mailbox $record) {
                            $record->warmupSchedules()->where('status', 'paused')->update(['status' => 'active']);
                            Notification::make()
                                ->title('Warmup reanudado')
                                ->body("Se ha reanudado el warmup para {$record->email}")
                                ->success()
                                ->send();
                        }),

                    Tables\Actions\Action::make('mark_warm')
                        ->label('Marcar como caliente')
                        ->icon('heroicon-o-check-badge')
                        ->color('success')
                        // Visible mientras haya un warmup en curso (activo o pausado).
                        ->visible(fn (Mailbox $record) => $record->warmupSchedules()->whereIn('status', ['active', 'paused'])->exists())
                        ->requiresConfirmation()
                        ->modalHeading('Marcar buzón como caliente')
                        ->modalDescription('El buzón se dará por calentado y dejará de enviar correos de warmup de inmediato. Podrás reiniciar el warmup más adelante si lo necesitas.')
                        ->action(function (Mailbox $record) {
                            $record->warmupSchedules()
                                ->whereIn('status', ['active', 'paused'])
                                ->update(['status' => 'completed', 'completed_at' => now()]);
                            Notification::make()
                                ->title('Buzón marcado como caliente')
                                ->body("{$record->email} ya no enviará correos de warmup.")
                                ->success()
                                ->send();
                        }),
                ])
                    ->label('Warmup')
                    ->icon('heroicon-o-fire')
                    ->color('warning'),

                Tables\Actions\Action::make('refresh_quota')
                    ->label('Actualizar cuota')
                    ->icon('heroicon-o-arrow-path')
                    ->action(function (Mailbox $record) {
                        try {
                            $usage = app(QuotaSynchronizer::class)->sync($record);
                        } catch (QuotaReadException $e) {
                            // In production PHP-FPM cannot run doveadm (no privileges): the cron does it.
                            Notification::make()
                                ->title('No se pudo leer la cuota')
                                ->body('Desde el panel web puede no haber permisos para doveadm; el cron (mailcore:sync-quotas) la actualiza. '.$e->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        $usage === null
                            ? Notification::make()->title('Sin datos de cuota')->body('El lector de cuota no está activo o el servidor no conoce este buzón.')->warning()->send()
                            : Notification::make()->title('Cuota actualizada')->body("{$record->email}: {$usage->usedMb()} MB usados")->success()->send();
                    }),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('grant_webmail')
                        ->label('Dar acceso al webmail')
                        ->icon('heroicon-o-envelope-open')
                        ->action(fn (Collection $records) => Mailbox::whereKey($records->modelKeys())->update(['webmail_access' => true]))
                        ->deselectRecordsAfterCompletion(),
                    Tables\Actions\BulkAction::make('revoke_webmail')
                        ->label('Quitar acceso al webmail')
                        ->icon('heroicon-o-no-symbol')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->action(fn (Collection $records) => Mailbox::whereKey($records->modelKeys())->update(['webmail_access' => false]))
                        ->deselectRecordsAfterCompletion(),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMailboxes::route('/'),
            'create' => Pages\CreateMailbox::route('/create'),
            'edit' => Pages\EditMailbox::route('/{record}/edit'),
        ];
    }
}
