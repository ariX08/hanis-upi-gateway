<?php

namespace App\Support;

final class InstallerEntryPoint
{
    /**
     * Return the Laravel installer URL when the Render setup token is valid.
     *
     * The public/install.php file is executed directly by Apache because it
     * exists inside the document root. That bypasses Laravel's route table, so
     * this redirect must happen before the standalone cPanel installer loads.
     */
    public static function redirectPath(
        string $setupToken,
        string $requestMethod,
        ?string $step,
        string $scriptName
    ): ?string {
        if (preg_match('/\A[a-f0-9]{64}\z/', $setupToken) !== 1) {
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
