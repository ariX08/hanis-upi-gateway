<?php

use App\Support\InstallerEntryPoint;

require_once __DIR__.'/../app/Support/InstallerEntryPoint.php';

// Apache executes this physical file directly, before Laravel can match the
// /install.php route. Render must enter the Laravel installer so PostgreSQL
// and the environment-backed one-time setup token are available.
$setupToken = getenv('INSTALLER_SETUP_TOKEN');
if (! is_string($setupToken)) {
    $setupToken = '';
}

$renderExternalUrl = getenv('RENDER_EXTERNAL_URL');
$isRenderDeployment = is_string($renderExternalUrl) && trim($renderExternalUrl) !== '';

$requestMethod = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$step = isset($_GET['step']) && is_string($_GET['step']) ? $_GET['step'] : null;
$scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php');

$redirectPath = InstallerEntryPoint::redirectPath(
    $setupToken,
    $requestMethod,
    $step,
    $scriptName,
    $isRenderDeployment
);

if ($redirectPath !== null) {
    $status = in_array(strtoupper($requestMethod), ['GET', 'HEAD'], true) ? 302 : 303;

    header('Cache-Control: no-store, private');
    header('Location: '.$redirectPath, true, $status);
    exit;
}

// cPanel/VPS installations without the Render setup token keep the native
// MySQL-only browser installer, including its no-Composer fallback.
require __DIR__.'/../install.php';
