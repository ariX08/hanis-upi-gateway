@if (config('installer.setup_token'))
For Render Free, this value comes from the private <code>INSTALLER_SETUP_TOKEN</code> environment variable. Paste the same 64-character lowercase hexadecimal value configured in Render. It is consumed once and its SHA-256 hash is stored in your database. If a previous setup attempt failed after token consumption, rotate the Render secret to a new random value before retrying.
@else
Run <code>php artisan installer:token</code> in the application directory.
If you use a hosting File Manager, open the private <code>storage/installer-setup-token</code> file and copy the 64 characters before the colon.
@endif
