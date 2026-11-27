# Webmail — contrato entre ramas

Webmail tipo Gmail, desacoplado: una **cuenta** = un `MailStore` (lectura/escritura, IMAP) + un `MailSender` (SMTP o API como Mailjet). El servidor remoto es la fuente de verdad; la base de datos local es una caché para que la lista vaya instantánea.

## Núcleo congelado (no modificar sin coordinar)

| Pieza | Archivo |
|---|---|
| Contratos | `app/Webmail/Contracts/{MailStore,MailSender,IncomingDriver,OutgoingDriver}.php` |
| Datos | `app/Webmail/Data/*` |
| Punto de entrada | `app/Webmail/MailConnector.php` (`store($account)`, `sender($account)`, `validateIncoming/Outgoing`) |
| SSRF | `app/Webmail/Security/HostGuard.php` — **todo** acceso remoto pasa por `MailConnector` |
| Esquema | `mail_accounts`, `mail_folders`, `mail_messages` (migraciones `2026_11_27_*`) |
| Modelos | `MailAccount`, `MailFolder`, `MailMessage` |
| Tipos JSON | `resources/js/types/mail.ts` |

Si una rama necesita cambiar algo del núcleo: cambio mínimo, en un commit aparte con prefijo `core:`, y explicado en el resumen final.

## Reglas comunes

- Rutas: cada rama crea **su propio** `routes/webmail/<feature>.php`. Se carga dentro del grupo `/mail` con `auth` + Inertia ya aplicados; usa `Route::prefix('api')->name('api.')` para JSON. No toques `routes/web.php`.
- Autorización: un usuario solo accede a sus `MailAccount` (y sus carpetas/mensajes). Cada endpoint lo verifica; test incluido.
- Mensajes Message-ID siempre **sin** `<>` (`ImapStore::normalizeMessageId`).
- Credenciales: nunca se devuelven al frontend.
- Errores remotos: captura `ConnectionFailed` y responde 422/502 con un mensaje legible.
- Tests: `php vendor/bin/phpunit` (SQLite en memoria). Integración real contra `docker compose up -d dovecot mailpit` (IMAPS `127.0.0.1:1993`, cualquier usuario, contraseña `devpass`; SMTP `127.0.0.1:1025`; API mailpit `:8025`). Ver `tests/Integration/Webmail/DevServers.php`.
- Calidad: `php vendor/bin/pint`, `npm run typecheck`, `npm run build` en verde antes de terminar.
- Idioma de la interfaz: español.

## Ramas y responsabilidades

### A · `feat/webmail-accounts` — gestión de cuentas
- `routes/webmail/accounts.php`, `app/Http/Controllers/Webmail/AccountController.php`, `resources/js/Pages/Settings/Accounts.tsx`.
- `GET /mail/settings/accounts` (Inertia `Settings/Accounts`).
- `GET /mail/api/accounts` → `Account[]` · `GET /mail/api/providers` → `ProviderPreset[]`.
- `POST /mail/api/accounts/test` → prueba entrada y salida sin guardar.
- `POST /mail/api/accounts` → valida, **prueba conexión** y guarda. `PATCH /mail/api/accounts/{id}` (nombre, color, credenciales opcionales). `DELETE /mail/api/accounts/{id}`.
- Presets: MailCore (este servidor), Gmail (contraseña de aplicación), Outlook/Office 365, IMAP genérico; salida: SMTP o Mailjet.

### B · `feat/webmail-sync` — sincronización y lectura
- `app/Webmail/Sync/*`, job `SyncAccount`, comando `webmail:sync {account?}`, scheduler cada minuto en `routes/console.php`.
- Sync incremental por UID; reset si cambia `UIDVALIDITY`; resincroniza flags y detecta borrados en una ventana de los últimos N mensajes; calcula `thread_key` (raíz de `references`/`in_reply_to`, si no el propio `message_id`, si no `"uid:{folder}:{uid}"`) y `snippet`.
- `routes/webmail/mailbox.php`:
  - `GET /mail/api/folders` → `Folder[]` de todas las cuentas del usuario.
  - `GET /mail/api/conversations?view=&folder_id=&account_id=&q=&cursor=` → `Paginated<ConversationSummary>`.
  - `GET /mail/api/messages/{id}/thread` → `MessageDetail[]` (cuerpos en vivo, HTML **saneado** con `symfony/html-sanitizer`, imágenes remotas bloqueadas por defecto).
  - `GET /mail/api/messages/{id}/attachments/{index}` → descarga (`Content-Disposition: attachment`).
  - `POST /mail/api/accounts/{id}/sync` → sincroniza ya.

### C · `feat/webmail-compose` — acciones y redacción
- `routes/webmail/actions.php`, `app/Webmail/Compose/*`.
- `POST /mail/api/messages/actions` (`ActionRequest`): aplica en remoto vía `MailStore` y actualiza la caché (`is_seen`, `is_flagged`, carpeta…). Archivar = mover a la carpeta `archive` (crearla si no existe); papelera/spam por rol.
- Etiquetas: `POST/PATCH/DELETE /mail/api/labels` (carpetas sin rol).
- `POST /mail/api/send` (`SendRequest`, multipart): construye el MIME con `symfony/mime` (Message-ID propio, `In-Reply-To`/`References` en respuestas, reenvío con adjuntos originales), envía con `MailSender`, guarda copia en la carpeta `sent` con `append` (`\Seen`), marca `\Answered` en el original.
- Borradores: `POST /mail/api/drafts` (crear/actualizar → `append` a `drafts` con `\Draft`, borra la versión anterior), `DELETE /mail/api/drafts/{id}`.
- `GET /mail/api/contacts?q=` → autocompletado desde direcciones cacheadas.

### D · `feat/webmail-ui` — interfaz tipo Gmail
- `resources/js/**` (excepto `Pages/Settings/Accounts.tsx`), `resources/css/app.css`.
- Layout de Gmail: barra superior con búsqueda, botón "Redactar", sidebar (vistas + etiquetas + selector de cuenta / bandeja unificada), lista densa con acciones al pasar el ratón, panel de lectura con hilo, ventana de redacción flotante abajo a la derecha (minimizar/maximizar), atajos (`c` redactar, `j/k` mover, `o`/Enter abrir, `e` archivar, `#` papelera, `s` destacar, `r`/`a`/`f` responder/todos/reenviar, `/` buscar, `u` volver).
- Actualizaciones optimistas, cliente API tipado en `resources/js/lib/api.ts` sobre `types/mail.ts`; mientras los endpoints no existan, un mock activable (`?mock=1`) para desarrollar.
- HTML de los correos en `<iframe sandbox>` sin `allow-scripts`.
- Patrones de diseño de Gmail, sin su marca ni logos.

### E · `feat/admin-quota-roles` — admin
- Solo Filament / `app/Filament/**`, `app/Models/User.php`, `app/Providers/Filament/*`.
- Cuota real: interfaz `QuotaReader` con implementación `doveadm` (`doveadm -f json quota get -u <email>`) + fake; comando programado que actualiza `mailboxes.used_mb`; columna/indicador en la tabla de buzones. En prod PHP-FPM tiene `/etc` en solo lectura: el comando corre por cron/CLI.
- Roles: `admin` (accede a `/admin`) vs usuario de correo (solo `/mail`). `canAccessPanel` exige rol admin. Recurso Filament de usuarios (crear, activar, asignar rol, resetear contraseña). Revisa que las tablas de `spatie/laravel-permission` existan (migración) y añádela si falta.
