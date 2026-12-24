<?php

namespace App\Http\Middleware;

use App\Support\InstallationManager;
use Closure;
use Illuminate\Http\Request;

class RedirectToInstall
{
    public function __construct(private InstallationManager $installer) {}

    public function handle(Request $request, Closure $next)
    {
        $deploymentProbe = $request->is('__upi_deployment_check');
        $installerRequest = str_starts_with($request->path(), 'install');

        // Before the first migration, Render's configured database session
        // driver has no `sessions` table. The browser readiness probe must
        // use the same temporary file-session fallback as installer pages so
        // its GET/POST cookie and CSRF round-trip can complete.
        $preInstallProbe = $deploymentProbe && ! $this->installer->isInstalled();
        if ($installerRequest || $preInstallProbe) {
            if (config('session.driver') !== 'array') {
                $originalDriver = config('session.driver');
                config(['session.driver' => 'file']);

                try {
                    return $next($request);
                } finally {
                    config(['session.driver' => $originalDriver]);
                }
            }

            return $next($request);
        }

        if ($deploymentProbe) {
            return $next($request);
        }

        if (! $this->installer->isInstalled()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Application installation is required.'], 503);
            }

            return redirect()->route('install.index');
        }

        return $next($request);
    }
}
