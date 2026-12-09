# Cambiar el servidor de la API anterior a Laravel

Servidor: Ubuntu + Nginx + MariaDB en `vendora.peoplecore.com.co`.

| | Antes | Después |
|---|---|---|
| Carpeta | `/var/www/facturas_api` | `/var/www/vendora` |
| Configuración | `config/config.php` | `.env` |
| Base de datos | `facturas` | la misma, con las migraciones 008 y 009 |
| Direcciones | `/` (API) y `/admin` | las mismas, más `/app` |

**Plan:** Laravel se instala en una carpeta nueva y se prueba antes de tocar Nginx. El cambio se hace al final, cambiando la carpeta en la configuración de Nginx. La API anterior queda en su carpeta hasta que todo funcione, para poder volver atrás en un minuto.

La app y el portal no cambian de dirección. La clave de sesiones (`jwt_secret`) se conserva, así que los teléfonos siguen con la sesión abierta.

---

## 0. En tu PC: subir el código

El código de Laravel está en la rama `laravel`, que debe estar confirmada y subida a GitHub.

```powershell
cd C:\wamp64\www\AppFactura\facturas_api_laravel
npm run build                       # genera public/build (no va en git)
git add -A
git commit -m "Laravel 13 + suscripciones"
git push -u origin laravel
```

## 1. En el servidor: requisitos

```bash
php -v                 # Laravel 13 necesita PHP 8.3 o superior
sudo apt install php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-curl \
                 php8.3-xml php8.3-bcmath php8.3-zip unzip
composer --version || sudo apt install composer
```

Si el servidor tenía una versión de PHP anterior a 8.3, instala la 8.3 (por ejemplo desde `ppa:ondrej/php`). La línea `fastcgi_pass` del paso 6 debe apuntar a `php8.3-fpm.sock`.

## 2. Copia de seguridad (obligatoria)

```bash
sudo mysqldump --single-transaction facturas | gzip > ~/facturas-antes-laravel-$(date +%F).sql.gz
sudo cp /etc/nginx/sites-available/facturas_api ~/nginx-facturas_api.bak
```

## 3. Descargar Laravel en la carpeta nueva

```bash
sudo git clone -b laravel https://github.com/rubendario21/facturas_api.git /var/www/vendora
cd /var/www/vendora
sudo composer install --no-dev --optimize-autoloader
```

Sube `public/build` desde tu PC, porque esa carpeta no está en git. En PowerShell:

```powershell
scp -r C:\wamp64\www\AppFactura\facturas_api_laravel\public\build USUARIO@vendora.peoplecore.com.co:/tmp/build
```

Y luego en el servidor:

```bash
sudo rm -rf /var/www/vendora/public/build && sudo mv /tmp/build /var/www/vendora/public/build
```

## 4. Configuración `.env`

Mira los datos de la API anterior:

```bash
sudo cat /var/www/facturas_api/config/config.php
```

Crea el `.env`:

```bash
cd /var/www/vendora
sudo cp .env.example .env
sudo nano .env
```

Rellena estos valores:

- `DB_PORT=3306`, `DB_DATABASE`, `DB_USERNAME` y `DB_PASSWORD`: los de `config.php`. Normalmente el usuario es `facturas`.
- `VENDORA_JWT_SECRET`: **exactamente** el `jwt_secret` de `config.php`. Si pones otro, todos tendrán que volver a iniciar sesión.
- `ANTHROPIC_API_KEY`: la clave para leer comprobantes. Si la dejas vacía, los pagos quedan para revisión manual.
- `APP_DEBUG=false` y `APP_ENV=production`, que ya vienen así.

Genera la clave de Laravel y protege los archivos:

```bash
sudo php artisan key:generate
sudo chown -R root:www-data /var/www/vendora
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
sudo chmod 640 .env
```

## 5. Migrar la base de datos

El usuario `facturas` solo puede leer y escribir datos; no puede cambiar tablas. Por eso las migraciones se ejecutan como `root` de MariaDB, que en Ubuntu entra por el socket:

```bash
cd /var/www/vendora
sudo php artisan config:clear
sudo DB_USERNAME=root DB_PASSWORD= DB_SOCKET=/run/mysqld/mysqld.sock php database/migrate.php
```

Si `root` tiene contraseña:

```bash
read -s -p "Contraseña de root: " P; echo
sudo DB_USERNAME=root DB_PASSWORD="$P" php database/migrate.php
unset P
```

El script aplica solo lo que falte. Las migraciones 008 (suscripciones), 009 (descuento especial) y 010 (descripción de la oferta) agregan tablas y columnas sin borrar nada, y la API anterior sigue funcionando con ellas.

Después, cachea la configuración:

```bash
sudo -u www-data php artisan optimize
```

## 6. Nginx: apuntar a la carpeta nueva

Edita el sitio actual (conserva las líneas que añadió certbot):

```bash
sudo nano /etc/nginx/sites-available/facturas_api
```

En **cada** bloque `server` que tenga `root`:

1. Cambia `root /var/www/facturas_api/public;` por `root /var/www/vendora/public;`.
2. Cambia el bloque `location ~ \.php$ { ... }` por:

```nginx
    location /build/ {
        expires 1y;
        add_header Cache-Control "public, immutable" always;
        access_log off;
        try_files $uri =404;
    }

    location = /index.php {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
    }
    location ~ \.php$ { return 404; }
```

Deja igual `location /`, `location /assets/` y `client_max_body_size 10m`. El archivo completo de referencia está en `deploy/nginx.conf.example`.

Aplica el cambio:

```bash
sudo nginx -t && sudo systemctl reload nginx && sudo systemctl reload php8.3-fpm
```

## 7. Comprobar

```bash
curl https://vendora.peoplecore.com.co/status
tail -n 50 /var/www/vendora/storage/logs/laravel.log
```

`/status` debe responder `{"ok":true,...}` y el registro no debe mostrar errores.

Luego comprueba esto:

- [ ] La app (APK 1.7.2) inicia sesión y sincroniza.
- [ ] `https://vendora.peoplecore.com.co/admin` funciona: facturas, inventario y equipo.
- [ ] `https://vendora.peoplecore.com.co/app/plataforma/suscripciones` funciona con el superadministrador.
- [ ] Configura el QR y la llave de pago, y revisa las fechas de vencimiento de cada negocio. **Antes de dejar `SUBSCRIPTIONS_ENFORCE=true`**, asegúrate de que tus clientes no queden bloqueados por error. Mientras lo revisas, puedes poner `SUBSCRIPTIONS_ENFORCE=false` y luego ejecutar `sudo -u www-data php artisan optimize`.

## Volver atrás (si algo falla)

```bash
sudo cp ~/nginx-facturas_api.bak /etc/nginx/sites-available/facturas_api
sudo nginx -t && sudo systemctl reload nginx
```

La API anterior vuelve a responder con la misma base.

## 8. Quitar la API anterior (cuando todo funcione unos días)

```bash
sudo mv /var/www/facturas_api ~/facturas_api-anterior    # se guarda, no se borra todavía
```

Pasadas unas semanas sin problemas, puedes borrar `~/facturas_api-anterior`. Guarda antes una copia de su `config/config.php`, que tiene la clave de sesiones.

Si cambias el nombre del sitio de Nginx a `vendora`, hazlo con `mv` en `sites-available` y vuelve a crear el enlace en `sites-enabled`. Es opcional.

---

## Actualizar a una versión nueva de Laravel

En tu PC:

```powershell
cd C:\wamp64\www\AppFactura\facturas_api_laravel
npm run build
git push
```

Si cambió `public/build`, súbelo como en el paso 3. Luego, en el servidor:

```bash
cd /var/www/vendora
sudo mysqldump --single-transaction facturas | gzip > ~/facturas-$(date +%F).sql.gz
sudo git pull
sudo composer install --no-dev --optimize-autoloader
sudo php artisan config:clear
sudo DB_USERNAME=root DB_PASSWORD= DB_SOCKET=/run/mysqld/mysqld.sock php database/migrate.php
sudo -u www-data php artisan optimize
sudo systemctl reload php8.3-fpm
```
