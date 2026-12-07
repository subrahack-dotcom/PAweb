# FF KEY SELLING — Railway deployment

This package keeps the existing PHP application and its MySQL schema. It adds a Docker-based PHP/Apache runtime for Railway; it does not convert the application to Node.js or change its page/UI logic.

## Included deployment changes

- `Dockerfile`: PHP 8.2 + Apache, PDO MySQL, cURL and mbstring.
- `docker-entrypoint.sh`: binds Apache to Railway's `PORT` and uses `/data` for persistent uploads/config JSON.
- `config/database.php`: reads Railway MySQL variables (`MYSQLHOST`, `MYSQLPORT`, `MYSQLUSER`, `MYSQLPASSWORD`, `MYSQLDATABASE`) or equivalent `DB_*` variables.
- `.htaccess`: keeps existing clean URLs and avoids HTTPS redirect loops behind Railway's proxy.

## 1. Push the project to a PRIVATE GitHub repository

Upload the contents of this folder (not the ZIP itself) to a private repository. The archive contains configuration JSON files that may include payment, reseller and OAuth credentials. Do not publish this repository publicly. Rotate any credentials that have previously been shared or exposed.

## 2. Create Railway services

1. Create a Railway project and deploy this repository as a service. Railway will build using the included `Dockerfile`.
2. Add a Railway MySQL service to the same project.
3. In the PHP service's Variables tab, add references to the MySQL service:

   - `MYSQLHOST` = `${{MySQL.MYSQLHOST}}`
   - `MYSQLPORT` = `${{MySQL.MYSQLPORT}}`
   - `MYSQLUSER` = `${{MySQL.MYSQLUSER}}`
   - `MYSQLPASSWORD` = `${{MySQL.MYSQLPASSWORD}}`
   - `MYSQLDATABASE` = `${{MySQL.MYSQLDATABASE}}`

   Replace `MySQL` in the reference expressions if your database service has a different name. Alternatively, define `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`, and `DB_NAME` directly.

4. Add a Railway Volume to the PHP service and set its mount path to `/data`. This is important: it preserves uploaded files, logos and editable JSON settings across deployments. Do not mount the volume over `/var/www/html/config`.
5. In the PHP service's Networking settings, generate a public domain. The container listens on Railway's `PORT` variable.

## 3. Install the database and admin account

1. Open the generated Railway domain with `/install.php` appended.
2. Use the MySQL service's private connection values in the installer:
   - Database hostname: `MYSQLHOST`
   - Database name: `MYSQLDATABASE`
   - Database username: `MYSQLUSER`
   - Database password: `MYSQLPASSWORD`
3. Test the connection, then run the installer once. Use a strong, unique admin password.
4. The installer imports `master_install.sql` and creates the admin account. Its config-file rewrite may report a warning because this deployment reads credentials from environment variables; that warning does not mean the database import/admin creation failed. Confirm the installer reports success and verify login.
5. **After successful installation, remove `install.php` from the repository and redeploy.** Do not leave the installer publicly accessible. Keep `master_install.sql` private; `.htaccess` denies direct requests to SQL files.

## 4. Configure integrations

Check the admin settings after installation:

- Payment gateway URL/token and webhook URL.
- Reseller provider endpoint/API credentials.
- Google OAuth client ID/secret and callback URL (`https://YOUR-RAILWAY-DOMAIN/google-callback.php`).
- Site base URL / branding / support details.

Update payment provider webhook URLs to the Railway domain. Test a small/sandbox transaction first, including the webhook callback and wallet credit. Do not assume a successful browser redirect means the webhook works.

## Notes and limitations

- Railway hosting and database usage may not be permanently free; check current Railway plan/usage pricing before deploying.
- This is a PHP/MySQL app. Do not deploy it as a static Vercel site. Railway is the target for this package.
- No application feature or page was intentionally removed. Live payment/reseller/OAuth integrations still require valid provider credentials and correct callback URLs.
- The original installer writes credentials into `config/database.php`; this package intentionally uses environment variables instead so credentials are not baked into the repository. Its installer may display a config-write warning after successful DB import.
- Back up the Railway MySQL database and `/data` volume separately.
