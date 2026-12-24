@extends('install.layout')
@php
    $step = 2;
    $isRenderDeployment = $isRenderDeployment ?? false;
    $configuredDriver = config('database.default', 'mysql');
    $dbDriver = $isRenderDeployment
        ? 'pgsql'
        : old('db_connection', in_array($configuredDriver, ['mysql', 'pgsql'], true) ? $configuredDriver : 'mysql');
@endphp

@section('content')
<p class="installer-kicker">Step 2 · Database</p>
<h1 class="mt-2 text-2xl font-bold text-slate-950 sm:text-3xl">Connect your database</h1>
<p class="mt-2 text-sm leading-6 text-slate-500">
    @if ($isRenderDeployment)
        This Render deployment uses your existing HANIS Supabase PostgreSQL database.
    @else
        Choose MySQL / MariaDB or your existing Supabase PostgreSQL database.
    @endif
</p>

<form method="POST" action="{{ route('install.database.save') }}" class="mt-6 space-y-5">
    @csrf

    @if ($isRenderDeployment)
        <div class="installer-note px-4 py-3.5 text-sm leading-6 text-slate-600">
            @if ($isRenderSetupOpen)
                Temporary setup access is enabled for this Render service. Complete the initial setup, then switch <code>INSTALLER_SETUP_OPEN</code> back to <code>false</code> in Render.
            @else
                Initial setup is currently locked. In Render → Environment, set <code>INSTALLER_SETUP_OPEN=true</code> and deploy the change to unlock this one-time setup flow. Turn it back off after setup is complete.
            @endif
        </div>
    @else
        <div>
            <label class="label">Server setup authorization token</label>
            <input type="password" name="setup_token" class="input" autocomplete="off" required>
            <div class="mt-1 text-xs text-slate-500">@include('install.token-help')</div>
        </div>
    @endif
    <label class="flex items-start gap-2 text-sm text-slate-600"><input type="checkbox" name="license_acceptance" value="1" required class="mt-1"> <span>I have reviewed the included LICENSE file.</span></label>

    <div>
        <label class="label">App Name</label>
        <input type="text" name="app_name" value="{{ old('app_name', 'UPI Gateway') }}" class="input" required>
    </div>

    <div>
        <label class="label">App URL</label>
        <input type="url" name="app_url" value="{{ old('app_url', $detectedAppUrl ?? 'http://localhost') }}" class="input" placeholder="https://yourdomain.com" required>
        <div class="mt-1 text-xs text-slate-500">Auto-detected application URL. Ensure this includes HTTPS and any subdirectory path.</div>
    </div>

    <div>
        <label class="label" for="db_connection">Database provider</label>
        <select id="db_connection" name="db_connection" class="input">
            @unless ($isRenderDeployment)
                <option value="mysql" @selected($dbDriver === 'mysql')>MySQL 8 / MariaDB 10 or 11</option>
            @endunless
            <option value="pgsql" @selected($dbDriver === 'pgsql')>Supabase PostgreSQL</option>
        </select>
    </div>
    <div class="installer-note flex items-start gap-3 px-4 py-3.5 text-sm leading-6 text-slate-600">
        <x-icon name="shield" class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" />
        <span id="mysql_help" @class(['hidden' => $dbDriver !== 'mysql'])>Use the local MySQL / MariaDB database created by your hosting provider.</span>
        <span id="pgsql_help" @class(['hidden' => $dbDriver !== 'pgsql'])>Use Supabase Dashboard → Connect → Session pooler. Choose port 5432, copy its exact host and username, and keep SSL enabled. The installer creates a private upi_gateway schema automatically.</span>
    </div>

    <div id="database_fields" class="space-y-4">
        <div class="grid gap-3 sm:grid-cols-3">
            <div class="sm:col-span-2">
                <label class="label">Host</label>
                <input type="text" name="db_host" value="{{ old('db_host', $dbDriver === 'pgsql' ? '' : '127.0.0.1') }}" class="input" placeholder="{{ $dbDriver === 'pgsql' ? 'aws-0-region.pooler.supabase.com' : '127.0.0.1' }}">
            </div>
            <div>
                <label class="label">Port</label>
                <input type="text" name="db_port" value="{{ old('db_port', $dbDriver === 'pgsql' ? '5432' : '3306') }}" class="input" placeholder="{{ $dbDriver === 'pgsql' ? '5432' : '3306' }}">
            </div>
        </div>
        <div>
            <label class="label">Database Name</label>
            <input type="text" name="db_database" value="{{ old('db_database', $dbDriver === 'pgsql' ? 'postgres' : 'upi_gateway') }}" class="input" placeholder="{{ $dbDriver === 'pgsql' ? 'postgres' : 'upi_gateway' }}">
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label class="label">Username</label>
                <input type="text" name="db_username" value="{{ old('db_username', $dbDriver === 'pgsql' ? '' : 'root') }}" class="input" placeholder="{{ $dbDriver === 'pgsql' ? 'postgres.PROJECT_REF' : 'root' }}">
            </div>
            <div>
                <label class="label">Password</label>
                <input type="password" name="db_password" autocomplete="new-password" class="input">
            </div>
        </div>
    </div>

    <script>
        (() => {
            const selector = document.getElementById('db_connection');
            const mysqlHelp = document.getElementById('mysql_help');
            const pgsqlHelp = document.getElementById('pgsql_help');
            const host = document.querySelector('[name="db_host"]');
            const port = document.querySelector('[name="db_port"]');
            const database = document.querySelector('[name="db_database"]');
            const username = document.querySelector('[name="db_username"]');
            if (!selector) return;

            selector.addEventListener('change', () => {
                const isPostgres = selector.value === 'pgsql';
                mysqlHelp?.classList.toggle('hidden', isPostgres);
                pgsqlHelp?.classList.toggle('hidden', !isPostgres);
                host.placeholder = isPostgres ? 'aws-0-region.pooler.supabase.com' : '127.0.0.1';
                if (isPostgres && ['127.0.0.1', 'localhost'].includes(host.value.trim().toLowerCase())) {
                    // Do not silently submit the MySQL localhost default as a Supabase host.
                    host.value = '';
                }
                port.placeholder = isPostgres ? '5432' : '3306';
                if (port.value === '3306' || port.value === '5432' || !port.value) {
                    port.value = isPostgres ? '5432' : '3306';
                }
                database.placeholder = isPostgres ? 'postgres' : 'upi_gateway';
                if (database.value === 'upi_gateway' || database.value === 'postgres' || !database.value) {
                    database.value = isPostgres ? 'postgres' : 'upi_gateway';
                }
                username.placeholder = isPostgres ? 'postgres.PROJECT_REF' : 'root';
                if (username.value === 'root' && isPostgres) username.value = '';
            });
        })();
    </script>

    <div class="space-y-3 border-t pt-5">
        <h2 class="font-semibold text-slate-900">Application services</h2>
        <p class="text-xs text-slate-500">
            Production mode, debug off and a new encryption key are set automatically.
            @if ($isRenderDeployment)
                Render uses file-backed sessions so the installer works before the sessions table exists. Sessions may reset when the service is redeployed.
            @else
                Choose service drivers; workers and mail delivery must be checked after installation.
            @endif
        </p>
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="text-sm">Session storage
                <select name="session_driver" class="input">
                    @if ($isRenderDeployment)
                        <option value="file" selected>File</option>
                    @else
                        <option value="database">Database</option>
                        <option value="file">File</option>
                    @endif
                </select>
            </label>
            <label class="text-sm">Cache storage <select name="cache_store" class="input"><option value="database">Database</option><option value="file">File</option></select></label>
            <label class="text-sm">Queue <select name="queue_connection" class="input"><option value="database">Database</option><option value="redis">Redis</option></select></label>
            <label class="text-sm">Mail <select name="mail_mailer" class="input"><option value="log">Log only</option><option value="smtp">SMTP</option></select></label>
        </div>
        <p class="text-xs text-slate-500">For SMTP, enter a host, port and sender address. Leave these blank for log-only mail.</p>
        <div class="grid gap-3 sm:grid-cols-2">
            <input class="input" name="mail_host" placeholder="SMTP host" value="{{ old('mail_host') }}">
            <input class="input" name="mail_port" placeholder="SMTP port" value="{{ old('mail_port') }}">
            <input class="input" name="mail_username" placeholder="SMTP username" value="{{ old('mail_username') }}">
            <input class="input" type="password" name="mail_password" placeholder="SMTP password" autocomplete="off">
            <input class="input sm:col-span-2" type="email" name="mail_from_address" placeholder="Sender email" value="{{ old('mail_from_address') }}">
        </div>
    </div>

    @if ($errors->any())
        <div class="flex items-start gap-3 rounded-xl bg-red-50 ring-1 ring-red-200 px-4 py-3.5 text-sm leading-6 text-red-700">
            <x-icon name="alert" class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ $errors->first() }}</span>
        </div>
    @endif

    <button type="submit" class="btn btn-primary w-full justify-center py-2.5" @disabled($isRenderDeployment && ! $isRenderSetupOpen)>
        Test connection and continue <x-icon name="arrow-right" class="w-4 h-4" />
    </button>
</form>
@endsection
