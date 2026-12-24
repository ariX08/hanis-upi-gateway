<?php

namespace App\Http\Middleware;

use App\Support\DeploymentUrl;
use Closure;
use Illuminate\Http\Request;

class SetDeploymentBasePath
{
    public function handle(Request $request, Closure $next)
    {
        $base = rtrim((string) parse_url(config('app.url'), PHP_URL_PATH), '/');
        // During fresh setup, SCRIPT_NAME is the only configured mount point.
        if (! is_file(config('installer.env_path', base_path('.env')))) {
            $base = DeploymentUrl::basePath($request->server->all());
        }
        $path = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
        if ($base !== '' && $path !== $base && ! str_starts_with($path, $base.'/')) {
            abort(404);
        }
        // Requests in Laravel always entered through index.php, including the
        // routed /install.php compatibility URL. Native install.php bypasses this middleware.
        // Update only the script metadata. Reinitializing the entire Symfony request
        // here can reset method/body/header state before the router handles POSTs,
        // including the installer's cookie and CSRF session round-trip.
        $script = 'index.php';
        $scriptName = $base.'/'.$script;
        $request->server->set('SCRIPT_NAME', $scriptName);
        $request->server->set('PHP_SELF', $scriptName);
        $request->server->set('SCRIPT_FILENAME', public_path($script));

        return $next($request);
    }
}
