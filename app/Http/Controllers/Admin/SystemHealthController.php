<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\InstallationManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SystemHealthController extends Controller
{
    public function __invoke(InstallationManager $installer)
    {
        $checks = [];
        try {
            DB::connection()->select('SELECT 1');
            $checks['Database connection'] = 'PASS';
        } catch (Throwable) {
            $checks['Database connection'] = 'FAIL';
        }

        $checks['Application key'] = is_string(config('app.key')) && strlen((string) config('app.key')) >= 32 ? 'PASS' : 'FAIL';
        $checks['Storage writable'] = is_writable(storage_path()) && is_writable(storage_path('framework')) ? 'PASS' : 'FAIL';
        $checks['Installation lock'] = $installer->isInstalled() && is_file($installer->installedPath()) ? 'PASS' : 'FAIL';
        $checks['HTTPS application URL'] = str_starts_with((string) config('app.url'), 'https://') ? 'PASS' : 'CHECK';
        $checks['Queue driver'] = in_array(config('queue.default'), ['database', 'redis', 'sqs'], true) ? 'CONFIGURED' : 'CHECK';
        $checks['Scheduler'] = 'CHECK: confirm cron runs schedule:run every minute';
        $checks['Mail driver'] = config('mail.default') === 'log' ? 'CHECK' : 'CONFIGURED';

        try {
            $files = count(glob(database_path('migrations/*.php')) ?: []);
            $ran = Schema::hasTable('migrations') ? DB::table('migrations')->count() : 0;
            $checks['Migrations'] = $ran >= $files ? 'PASS' : 'CHECK';
        } catch (Throwable) {
            $checks['Migrations'] = 'FAIL';
        }

        foreach (['ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pdo', 'session', 'tokenizer', 'xml'] as $extension) {
            $checks['PHP '.$extension] = extension_loaded($extension) ? 'PASS' : 'FAIL';
        }
        $databaseDriverExtension = match (DB::getDefaultConnection()) {
            'pgsql' => 'pdo_pgsql',
            'mysql' => 'pdo_mysql',
            default => null,
        };
        if ($databaseDriverExtension !== null) {
            $checks['PHP '.$databaseDriverExtension] = extension_loaded($databaseDriverExtension) ? 'PASS' : 'FAIL';
        }

        return view('admin.system-health', ['checks' => $checks]);
    }
}
