# Puesta en producción de AEC

Guía para dejar AEC funcionando en un servidor propio con HTTPS, correo real, inicio de sesión único (SSO) y copias de seguridad. Se tarda alrededor de una hora la primera vez.

## 1. Lo que hay que contratar o tener

| Qué | Recomendación | Coste orientativo |
|-----|---------------|-------------------|
| Servidor | VPS con Ubuntu 24.04, 2 vCPU, 4 GB RAM, 40 GB disco (Hetzner, OVH, DigitalOcean, Azure, AWS Lightsail…) | 5–20 €/mes |
| Dominio | Un subdominio de la empresa, p. ej. `aec.empresa.com` | 0 € si ya hay dominio |
| Correo | Un buzón o servicio SMTP: Microsoft 365, Google Workspace, Brevo o Amazon SES | 0–10 €/mes |
| Copias fuera del servidor | Otro servidor, un bucket S3/Backblaze o el almacenamiento de backups del proveedor | 1–5 €/mes |

## 2. DNS

En el proveedor del dominio, crea un registro **A** (y **AAAA** si el servidor tiene IPv6) de `aec.empresa.com` apuntando a la IP del servidor. Espera a que resuelva:

```bash
dig +short aec.empresa.com
```

En el cortafuegos del servidor/proveedor abre solo los puertos **22** (SSH), **80** y **443**.

## 3. Instalar Docker y la aplicación

```bash
# En el servidor, como usuario con sudo
curl -fsSL https://get.docker.com | sh
sudo usermod -aG docker $USER && newgrp docker

sudo mkdir -p /opt/aec && sudo chown $USER /opt/aec
git clone https://github.com/eric-aparicio/AEC.git /opt/aec
cd /opt/aec
cp deploy/.env.production.example .env
```

Genera la clave de la aplicación y una contraseña para la base de datos:

```bash
docker compose build app
docker compose run --rm --no-deps --entrypoint php app artisan key:generate --show   # copia el resultado en APP_KEY
openssl rand -base64 24                                                               # cópialo en DB_PASSWORD
```

Edita `.env` y rellena todo lo marcado con `CHANGE`: `APP_KEY`, `APP_URL`, `APP_DOMAIN`, `ACME_EMAIL`, `DB_PASSWORD` y el bloque de correo (sección 4).

> **Guarda `APP_KEY` en un gestor de contraseñas.** Cifra los secretos de la verificación en dos pasos y de SSO: si se pierde, todos los usuarios tendrán que volver a configurar la verificación en dos pasos.

Arranca:

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps   # todo "healthy"/"running"
```

Caddy pide el certificado HTTPS automáticamente. Abre `https://aec.empresa.com`: debe salir la pantalla de inicio de sesión con candado.

Crea tu cuenta de administrador de plataforma:

```bash
docker compose exec app php artisan aec:platform-admin tu@empresa.com --name="Tu Nombre"
```

Y la primera organización: entra en `https://aec.empresa.com/register` y regístrala; quien la registra queda como administrador de esa organización. Después, si no quieres que nadie más pueda crear organizaciones, pon `AEC_REGISTRATION=false` en `.env` y reinicia (sección 8).

> No ejecutes `db:seed` en producción: crea los usuarios de demostración con contraseña `password`.

## 4. Correo

1. Elige un proveedor y descomenta su bloque en `.env` (`MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`).
   - **Microsoft 365:** usa un buzón con licencia y activa *SMTP AUTH* en ese buzón (Centro de administración de Microsoft 365 → Usuarios → el buzón → Correo → Administrar aplicaciones de correo electrónico → *SMTP autenticado*).
   - **Google Workspace:** activa la verificación en dos pasos en la cuenta y crea una *contraseña de aplicación*; esa es `MAIL_PASSWORD`.
   - **Brevo / Amazon SES:** verifica el dominio en el panel del proveedor y usa sus credenciales SMTP.
2. Añade en el DNS los registros **SPF** y **DKIM** que indique el proveedor (y un **DMARC** si no existe). Sin ellos los avisos acaban en spam.
3. Aplica y prueba:

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d
docker compose exec app php artisan tinker --execute="Mail::raw('Prueba AEC', fn (\$m) => \$m->to('tu@empresa.com')->subject('Prueba AEC'));"
```

Los avisos de la aplicación salen por la cola (servicio `worker`). En la base de datos, `notification_logs` muestra cada correo como `queued`, `sent` o `failed`; si se quedan en `queued`, revisa `docker compose logs worker`.

## 5. Inicio de sesión único (SSO)

En AEC, como administrador de la organización: **Organización → Seguridad de acceso**. Ahí aparece la **URL de redirección** (`https://aec.empresa.com/sso/callback`), que hay que registrar en el proveedor.

### Microsoft Entra ID

1. Portal de Azure → **Microsoft Entra ID → Registros de aplicaciones → Nuevo registro**.
2. Nombre: `AEC`. Tipos de cuenta: *solo este directorio*. URI de redirección: plataforma **Web**, `https://aec.empresa.com/sso/callback`.
3. En la aplicación creada copia el **Id. de aplicación (cliente)** y el **Id. de directorio (inquilino)**.
4. **Certificados y secretos → Nuevo secreto de cliente**; copia el **valor** (solo se ve una vez) y apunta la fecha de caducidad para renovarlo.
5. **Permisos de API:** deja `openid`, `profile`, `email` (Microsoft Graph, delegados).
6. En AEC rellena:
   - URL del emisor: `https://login.microsoftonline.com/<Id. de inquilino>/v2.0`
   - ID de cliente y secreto de cliente: los copiados.
   - Dominios permitidos: `empresa.com`.

### Google Workspace

1. Google Cloud Console → crea un proyecto → **APIs y servicios → Pantalla de consentimiento de OAuth**: tipo *Interno*.
2. **Credenciales → Crear credenciales → ID de cliente de OAuth**: tipo *Aplicación web*, URI de redirección autorizado `https://aec.empresa.com/sso/callback`.
3. En AEC: URL del emisor `https://accounts.google.com`, el ID y el secreto de cliente, y los dominios permitidos.

### Okta / Keycloak / otros OIDC

Crea una aplicación *OIDC Web* con *authorization code*, la misma URL de redirección y los scopes `openid email profile`. La URL del emisor es la que publica el proveedor en `/.well-known/openid-configuration`.

> Por seguridad, AEC no deja usar en *Dominios permitidos* dominios de correo público ni dominios que ya use otra organización de la plataforma.

### Probarlo

1. Guarda la configuración (AEC comprueba que el emisor responde).
2. En una ventana privada, en la pantalla de inicio de sesión, pulsa **Entrar con SSO** y escribe un correo del dominio.
3. Cuando funcione, decide:
   - **Crear cuentas automáticamente:** los usuarios nuevos del dominio entran como solicitantes.
   - **Solo SSO:** desactiva la contraseña para todos salvo los administradores de la organización (que la conservan como acceso de emergencia si el proveedor falla).

## 6. Copias de seguridad

`deploy/backup.sh` guarda cada día la base de datos y los archivos adjuntos en `BACKUP_DIR`, comprueba que la copia está completa y borra las de más de `BACKUP_KEEP_DAYS` días.

```bash
sudo mkdir -p /var/backups/aec && sudo chown $USER /var/backups/aec
./deploy/backup.sh                       # primera copia manual
crontab -e
# añade:
30 2 * * * cd /opt/aec && ./deploy/backup.sh >> /var/log/aec-backup.log 2>&1
```

**Copia fuera del servidor (obligatorio):** sincroniza `BACKUP_DIR` con otro sitio, por ejemplo con `rclone` a un bucket S3/Backblaze:

```bash
45 2 * * * rclone sync /var/backups/aec remoto:aec-backups
```

**Restaurar** (sustituye los datos actuales):

```bash
./deploy/restore.sh /var/backups/aec/20261208-023000
```

Haz una restauración de prueba en otro servidor al menos una vez al trimestre: una copia que nunca se ha restaurado no es una copia comprobada.

## 7. Actualizar la aplicación

```bash
cd /opt/aec
./deploy/backup.sh
git pull
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

Las migraciones se aplican solas al arrancar el contenedor `app`.

## 8. Ajustes útiles de `.env`

| Variable | Efecto |
|----------|--------|
| `AEC_REGISTRATION=false` | Oculta y desactiva el registro público de organizaciones. |
| `APP_LOCALE=es` | Idioma por defecto para quien no lo haya elegido. |
| `SESSION_LIFETIME=120` | Minutos de inactividad antes de cerrar la sesión. |
| `LOG_LEVEL=warning` | Nivel de detalle del log (`docker compose logs app`). |

Después de cambiar `.env`: `docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d`.

## 9. Lista de comprobación final

- [ ] `https://aec.empresa.com` abre con candado y `http://` redirige a `https://`.
- [ ] `APP_DEBUG=false` y `APP_ENV=production` (un error no debe mostrar código).
- [ ] `APP_KEY` y `DB_PASSWORD` guardados en un gestor de contraseñas.
- [ ] Llega el correo de prueba y no cae en spam.
- [ ] Un aviso real llega: crea una solicitud de prueba y comprueba que el aprobador recibe el correo.
- [ ] SSO probado con un usuario real del dominio.
- [ ] Verificación en dos pasos activada al menos en las cuentas de administrador (u obligatoria para la organización).
- [ ] Registro público desactivado si no se quiere (`AEC_REGISTRATION=false`).
- [ ] Copia de seguridad diaria en cron, copia fuera del servidor y una restauración probada.
- [ ] `docker compose ps` muestra `app`, `worker`, `scheduler`, `db` y `caddy` en marcha.
- [ ] Sin datos de demostración (`acme.local`) en la base de datos.
- [ ] Recordatorio en el calendario para renovar el secreto de cliente de SSO antes de que caduque.

## 10. Problemas frecuentes

| Síntoma | Causa probable |
|---------|----------------|
| Caddy no obtiene el certificado | El DNS aún no apunta al servidor o los puertos 80/443 están cerrados. `docker compose logs caddy`. |
| Los enlaces de los correos van a `http://` o a `localhost` | `APP_URL` mal puesto. Corrígelo y reinicia. |
| Los correos se quedan en `queued` | El servicio `worker` está parado o el SMTP rechaza las credenciales: `docker compose logs worker`. |
| "No se pudo contactar con el proveedor de identidad" al guardar SSO | URL del emisor mal escrita (Entra necesita `/v2.0` al final) o el servidor no tiene salida a Internet. |
| "El dominio … no se puede usar en esta organización" | Es un dominio de correo público (gmail.com, outlook.com…) o ya lo usa otra organización de la plataforma. |
| SSO vuelve con error tras iniciar sesión en Microsoft/Google | La URL de redirección registrada no coincide exactamente (https, sin barra final). |
