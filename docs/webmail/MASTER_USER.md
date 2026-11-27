# Acceso de administrador a buzones (usuario maestro de Dovecot)

Un admin del webmail abre cualquier buzón de MailCore sin conocer su contraseña. La app se autentica en Dovecot como `<buzón>*<usuario-maestro>` con la contraseña maestra. Esa contraseña vive solo en el `.env` del servidor; las cuentas guardan únicamente `mailbox_id`.

Control de acceso en la app: solo usuarios con rol `admin`/`super_admin`, comprobado al crear la cuenta **y en cada conexión** (quitar el rol corta el acceso al momento).

## 1. Dovecot (producción)

Comprueba la versión: `dovecot --version`.

Genera la contraseña maestra y su hash:

```bash
openssl rand -base64 32            # guárdala: va al .env de la app
doveadm pw -s ARGON2ID             # pega la contraseña; copia el hash
```

`/etc/dovecot/master-users` (permisos `640`, propietario `root:dovecot`):

```
pit-webmail:{ARGON2ID}$argon2id$v=19$...
```

### Dovecot 2.3 (Ubuntu 22.04) — en `conf.d/10-auth.conf`, antes del `!include auth-sql.conf.ext` (o el passdb que uses):

```
auth_master_user_separator = *
passdb {
  driver = passwd-file
  args = /etc/dovecot/master-users
  master = yes
  result_success = continue
}
```

### Dovecot 2.4

```
auth_master_user_separator = *
passdb passwd-file {
  passwd_file_path = /etc/dovecot/master-users
  master = yes
  result_success = continue
}
```

`result_success = continue` hace que Dovecot compruebe además que el buzón destino existe en el passdb normal.

Recarga y prueba (debe responder `OK Logged in`):

```bash
systemctl reload dovecot
openssl s_client -quiet -connect 127.0.0.1:993 <<'EOF'
a1 LOGIN "buzon@tudominio.com*pit-webmail" "CONTRASEÑA_MAESTRA"
a2 LOGOUT
EOF
```

Si usas el plugin `acl`, el usuario maestro queda sujeto a ACL: añade `acl_user = %{user}` (o una ACL global para `pit-webmail`).

## 2. App (`.env`)

```
WEBMAIL_MASTER_USER=pit-webmail
WEBMAIL_MASTER_PASSWORD=...           # la contraseña en claro de arriba
WEBMAIL_MAILCORE_IMAP_HOST=127.0.0.1  # misma máquina que Dovecot
WEBMAIL_MAILCORE_IMAP_PORT=993
WEBMAIL_MAILCORE_IMAP_ENCRYPTION=ssl
WEBMAIL_MAILCORE_IMAP_VALIDATE_CERT=false   # el cert es del hostname público, no de 127.0.0.1
# Envío: Postfix autentica contra Dovecot (SASL), así que el maestro sirve también para SMTP…
WEBMAIL_MAILCORE_SMTP_HOST=127.0.0.1
WEBMAIL_MAILCORE_SMTP_PORT=587
WEBMAIL_MAILCORE_SMTP_ENCRYPTION=starttls
WEBMAIL_MAILCORE_SMTP_VALIDATE_CERT=false
WEBMAIL_MAILCORE_SMTP_AUTH=true
# …o, con la app en el mismo host (127.0.0.1 en mynetworks), relay sin auth:
# WEBMAIL_MAILCORE_SMTP_PORT=25  WEBMAIL_MAILCORE_SMTP_ENCRYPTION=none  WEBMAIL_MAILCORE_SMTP_AUTH=false
```

Conectar a `127.0.0.1` es seguro aquí: el host lo fija el servidor, no el usuario, así que no pasa por el guard SSRF.

## 3. Uso

**Acceso de los buzones de Nebulio al webmail** (lo decide el admin, desactivado por defecto):

- `/admin` → Buzones → columna **Webmail** (interruptor), filtro "Acceso webmail" y acciones en bloque "Dar / Quitar acceso al webmail".
- El dueño entra en `/mail` con la dirección del buzón y **la misma contraseña del IMAP/SMTP** (se comprueba contra `mailboxes.password`, el hash que lee Dovecot). La primera vez se le crea su usuario PiT y su buzón queda conectado.
- Quitar el acceso, desactivar el buzón o borrarlo corta la sesión en la siguiente petición y la conexión al buzón.
- Un usuario de buzón solo ve su buzón: no entra en `/admin`, no abre otros buzones ni añade cuentas externas (eso es solo de admins).
- Si ya existe un usuario PiT con esa misma dirección, el login con la contraseña del buzón se rechaza (no puede suplantar a un admin).
- Las contraseñas de buzón anteriores al arreglo argon2id (2026-09-09) que sigan en texto plano no sirven para entrar: hay que resetearlas desde el panel.

**Admins**: abren cualquier buzón desde `/admin` → Buzones → **Abrir en webmail**, o en el webmail → Ajustes → Cuentas → **Buzón de Nebulio (administrador)**. API: `GET /mail/api/mailcore/mailboxes`, `POST /mail/api/mailcore/mailboxes/{id}/connect`.

## Desarrollo

`docker compose up -d dovecot` ya trae el maestro (`docker/dovecot/dovecot.conf`, usuario `pit-webmail`, contraseña `devmaster`).
