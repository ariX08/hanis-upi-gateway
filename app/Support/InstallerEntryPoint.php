<?php

namespace App\Support;

final class InstallerEntryPoint
{
    /**
     * Return the Laravel installer URL for Render, or for an explicitly
     * configured environment-backed setup token on other hosting platforms.
     *
     * Apache executes public/install.php directly because it is a physical
     * file in the document root. This bypasses Laravel's route table, so the
     * redirect must happen before the standalone cPanel installer loads.
     */
    public static function redirectPath(
        string $setupToken,
        string $requestMethod,
        ?string $step,
        string $scriptName,
        bool $isRenderDeployment = false
    ): ?string {
        if (! $isRenderDeployment && preg_match('/\A[a-f0-9]{64}\z/', $setupToken) !== 1) {
            return null;
        }

        $basePath = dirname(str_replace('\\', '/', $scriptName));
        $basePath = $basePath === '.' || $basePath === '/' ? '' : rtrim($basePath, '/');

        $destination = strtoupper($requestMethod) === 'GET' && $step === 'database'
            ? '/install/database'
            : '/install';

        return $basePath.$destination;
    }
}
