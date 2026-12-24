<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfInstalled;
use App\Http\Middleware\RedirectToInstall;
use App\Models\User;
use App\Services\VerificationNodeIdentity;
use App\Support\InstallationManager;
use App\Support\InstallerEntryPoint;
use Dotenv\Loader\Loader;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class InstallationWizardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        config([
            'installer.setup_lock_path' => storage_path('framework/testing/installer-lock'),
            'installer.in_progress_path' => storage_path('framework/testing/installer-progress'),
        ]);
        file_put_contents(config('installer.in_progress_path'), str_repeat('c', 64));
        chmod(config('installer.in_progress_path'), 0600);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        @unlink(config('installer.setup_lock_path'));
        @unlink(config('installer.in_progress_path'));
        parent::tearDown();
    }

    private function authorizeSetup(): void
    {
        $this->withSession(['installer.setup_authorized' => true]);
    }

    private function beginInstallation(): void
    {
        @unlink(config('installer.installed_path'));
    }

    public function test_first_access_redirects_to_installer_when_not_configured(): void
    {
        $this->beginInstallation();

        $this->get('/')->assertRedirect(route('install.index'));
        $this->get(route('install.index'))
            ->assertOk()
            ->assertSee('Readiness')
            ->assertSee('Checking...')
            ->assertSee('PDO MySQL')
            ->assertSee('PDO SQLite')
            ->assertDontSee('Setup Password')
            ->assertSee('Next');

        // Database configuration page is accessible without password
        $this->get(route('install.database'))
            ->assertOk()
            ->assertSee('MySQL / MariaDB')
            ->assertSee('Supabase PostgreSQL')
            ->assertDontSee('SQLite')
            ->assertDontSee('Setup Password');

        // Sensitive steps require database authorization
        $this->get(route('install.migrate'))->assertStatus(403);
        $this->get(route('install.admin'))->assertStatus(403);
    }

    public function test_uninstalled_deployment_probe_uses_file_sessions_before_database_migrations(): void
    {
        config(['session.driver' => 'database']);
        $installer = Mockery::mock(InstallationManager::class);
        $installer->shouldReceive('isInstalled')->once()->andReturn(false);
        $request = Request::create('/__upi_deployment_check', 'GET');

        $response = (new RedirectToInstall($installer))->handle(
            $request,
            fn () => response(config('session.driver')),
        );

        $this->assertSame('file', $response->getContent());
        $this->assertSame('database', config('session.driver'));
    }

    public function test_laravel_admin_readiness_check_uses_laravel_session_probe_route(): void
    {
        $html = view('install.hosting-check', [
            'deploymentUrl' => 'https://hanis-upi-gateway-staging.onrender.com',
            'serverReady' => true,
            'nativeInstaller' => false,
        ])->render();

        $this->assertStringContainsString("const native = nativeInstaller && routing?.runtime !== 'laravel';", $html);
        $this->assertStringNotContainsString("const native = routing.runtime !== 'laravel';", $html);
    }

    public function test_render_deployment_probe_bootstraps_laravel_for_session_and_csrf(): void
    {
        $entryPoint = file_get_contents(public_path('index.php'));

        $this->assertIsString($entryPoint);
        $renderDetection = strpos($entryPoint, '$renderExternalUrl = getenv(\'RENDER_EXTERNAL_URL\');');
        $legacyProbeShortcut = strpos($entryPoint, 'if (! $isRenderDeployment && ! is_file(__DIR__.\'/../storage/installed\')');
        $laravelBootstrap = strpos($entryPoint, '$app->handleRequest(Request::capture());');

        $this->assertNotFalse($renderDetection);
        $this->assertNotFalse($legacyProbeShortcut);
        $this->assertNotFalse($laravelBootstrap);
        $this->assertLessThan($legacyProbeShortcut, $renderDetection);
        $this->assertLessThan($laravelBootstrap, $legacyProbeShortcut);
        $this->assertStringContainsString(
            'if (! $isRenderDeployment && ! is_file(__DIR__.\'/../storage/installed\')',
            $entryPoint
        );
    }

    public function test_deployment_session_probe_preserves_session_between_get_and_post(): void
    {
        $this->beginInstallation();
        config(['session.driver' => 'file']);

        $probeResponse = $this->getJson('/__upi_deployment_check')->assertOk();
        $probe = $probeResponse->json('probe');
        $csrfToken = $probeResponse->json('csrf_token');
        $sessionCookie = $probeResponse->getCookie(config('session.cookie'), false);

        $this->assertIsString($probe);
        $this->assertNotSame('', $probe);
        $this->assertIsString($csrfToken);
        $this->assertNotSame('', $csrfToken);
        $this->assertNotNull($sessionCookie);

        $this->withCookie(config('session.cookie'), $sessionCookie->getValue())
            ->postJson('/__upi_deployment_check', [
                '_token' => $csrfToken,
                'probe' => $probe,
            ])
            ->assertOk()
            ->assertExactJson(['session' => true, 'csrf' => true]);
    }

    public function test_render_setup_can_resume_admin_step_after_file_session_is_lost(): void
    {
        $this->beginInstallation();
        $previousRenderUrl = getenv('RENDER_EXTERNAL_URL');
        $previousSetupOpen = config('installer.setup_open');
        putenv('RENDER_EXTERNAL_URL=https://hanis-upi-gateway-staging.onrender.com');
        config(['installer.setup_open' => true]);
        // Render may clear storage/framework state when a new container starts.
        @unlink(config('installer.in_progress_path'));

        try {
            $this->withoutMiddleware([RedirectIfInstalled::class, RedirectToInstall::class]);

            $this->get(route('install.migrate'))
                ->assertOk()
                ->assertSee('Prepare the application');

            $this->get(route('install.admin'))
                ->assertOk()
                ->assertSee('Create your admin account')
                ->assertSee('Confirm Password')
                ->assertSee('data-deployment-submit', false);
        } finally {
            if ($previousRenderUrl === false) {
                putenv('RENDER_EXTERNAL_URL');
            } else {
                putenv('RENDER_EXTERNAL_URL='.$previousRenderUrl);
            }
            config(['installer.setup_open' => $previousSetupOpen]);
        }
    }

    public function test_render_database_step_defaults_to_supabase_postgresql_only(): void
    {
        $this->beginInstallation();
        $previousRenderUrl = getenv('RENDER_EXTERNAL_URL');
        putenv('RENDER_EXTERNAL_URL=https://hanis-upi-gateway-staging.onrender.com');

        try {
            $this->get(route('install.database'))
                ->assertOk()
                ->assertSee('This Render deployment uses your existing HANIS Supabase PostgreSQL database.')
                ->assertSee('value="pgsql" selected', false)
                ->assertDontSee('value="mysql"', false)
                ->assertDontSee('name="setup_token"', false)
                ->assertSee('<option value="file" selected>File</option>', false);
        } finally {
            if ($previousRenderUrl === false) {
                putenv('RENDER_EXTERNAL_URL');
            } else {
                putenv('RENDER_EXTERNAL_URL='.$previousRenderUrl);
            }
        }
    }

    public function test_render_entrypoint_can_replace_env_without_making_source_files_writable(): void
    {
        $entrypoint = file_get_contents(base_path('docker/render-entrypoint.sh'));

        $this->assertIsString($entrypoint);
        $this->assertStringContainsString('chgrp www-data .', $entrypoint);
        $this->assertStringContainsString('chmod 1775 .', $entrypoint);
        $this->assertStringContainsString('sticky bit', $entrypoint);
    }

    public function test_render_blueprint_uses_file_sessions_before_database_migrations(): void
    {
        $blueprint = file_get_contents(base_path('render.yaml'));

        $this->assertIsString($blueprint);
        $this->assertMatchesRegularExpression(
            '/key:\s*SESSION_DRIVER\s*\n\s*value:\s*file\b/',
            $blueprint
        );
    }

    public function test_render_database_step_hides_token_and_explains_temporary_setup_switch(): void
    {
        $this->beginInstallation();
        $previousRenderUrl = getenv('RENDER_EXTERNAL_URL');
        $previousSetupOpen = config('installer.setup_open');
        putenv('RENDER_EXTERNAL_URL=https://hanis-upi-gateway-staging.onrender.com');
        config(['installer.setup_open' => true]);

        try {
            $this->get(route('install.database'))
                ->assertOk()
                ->assertSee('Temporary setup access is enabled')
                ->assertDontSee('name="setup_token"', false)
                ->assertSee('INSTALLER_SETUP_OPEN');
        } finally {
            if ($previousRenderUrl === false) {
                putenv('RENDER_EXTERNAL_URL');
            } else {
                putenv('RENDER_EXTERNAL_URL='.$previousRenderUrl);
            }
            config(['installer.setup_open' => $previousSetupOpen]);
        }
    }

    public function test_render_database_step_is_locked_when_temporary_setup_switch_is_off(): void
    {
        $this->beginInstallation();
        $previousRenderUrl = getenv('RENDER_EXTERNAL_URL');
        $previousSetupOpen = config('installer.setup_open');
        putenv('RENDER_EXTERNAL_URL=https://hanis-upi-gateway-staging.onrender.com');
        config(['installer.setup_open' => false]);

        try {
            $this->get(route('install.database'))
                ->assertOk()
                ->assertSee('Initial setup is currently locked')
                ->assertDontSee('name="setup_token"', false)
                ->assertDontSee('INSTALLER_SETUP_TOKEN');
        } finally {
            if ($previousRenderUrl === false) {
                putenv('RENDER_EXTERNAL_URL');
            } else {
                putenv('RENDER_EXTERNAL_URL='.$previousRenderUrl);
            }
            config(['installer.setup_open' => $previousSetupOpen]);
        }
    }

    public function test_render_database_save_uses_temporary_setup_switch_without_a_token(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('The PostgreSQL PDO extension is required for this Render-specific installer test.');
        }

        $this->beginInstallation();
        $previousRenderUrl = getenv('RENDER_EXTERNAL_URL');
        $previousSetupOpen = config('installer.setup_open');
        $previousSetupToken = config('installer.setup_token');
        $previousSessionCookie = config('session.cookie');
        $renderSessionCookie = 'upi_gateway_test_session';
        putenv('RENDER_EXTERNAL_URL=https://hanis-upi-gateway-staging.onrender.com');
        config([
            'installer.setup_open' => true,
            'installer.setup_token' => null,
            // Simulate the name active on the initial installer GET.
            'session.cookie' => 'laravel-session',
        ]);

        try {
            $this->withoutMiddleware([RedirectIfInstalled::class, RedirectToInstall::class]);
            $installer = Mockery::mock(InstallationManager::class)->makePartial();
            $installer->shouldReceive('testDatabaseConnection')->once();
            $installer->shouldReceive('writeEnvironment')->once()
                ->andReturnUsing(function () use ($renderSessionCookie): void {
                    // The real writer changes this when it writes SESSION_COOKIE.
                    config(['session.cookie' => $renderSessionCookie]);
                });
            $installer->shouldNotReceive('consumeSetupToken');
            $this->app->instance(InstallationManager::class, $installer);

            $this->post(route('install.database.save'), [
                'db_connection' => 'pgsql',
                'db_host' => 'aws-0-us-east-1.pooler.supabase.com',
                'db_port' => 5432,
                'db_database' => 'postgres',
                'db_username' => 'postgres.projectref',
                'db_password' => 'test-password',
                'app_url' => 'https://hanis-upi-gateway-staging.onrender.com',
                'app_name' => 'UPI Gateway',
                'license_acceptance' => '1',
            ])->assertRedirect(route('install.migrate'))
                ->assertCookie($renderSessionCookie);

            $this->assertSame($renderSessionCookie, $this->app['session']->driver()->getName());
            $this->assertTrue(session('installer.setup_authorized'));
        } finally {
            if ($previousRenderUrl === false) {
                putenv('RENDER_EXTERNAL_URL');
            } else {
                putenv('RENDER_EXTERNAL_URL='.$previousRenderUrl);
            }
            config([
                'installer.setup_open' => $previousSetupOpen,
                'installer.setup_token' => $previousSetupToken,
                'session.cookie' => $previousSessionCookie,
            ]);
        }
    }

    public function test_render_install_php_redirects_to_the_laravel_database_form(): void
    {
        $this->beginInstallation();
        config(['installer.setup_token' => str_repeat('d', 64)]);

        $this->get('/install.php?step=database')
            ->assertRedirect(route('install.database'));
    }

    public function test_render_public_installer_entrypoint_routes_render_before_legacy_wizard(): void
    {
        $token = str_repeat('d', 64);

        $this->assertSame(
            '/install/database',
            InstallerEntryPoint::redirectPath('', 'GET', 'database', '/install.php', true)
        );
        $this->assertSame(
            '/install',
            InstallerEntryPoint::redirectPath('', 'GET', null, '/install.php', true)
        );
        $this->assertSame(
            '/gateway/install/database',
            InstallerEntryPoint::redirectPath($token, 'GET', 'database', '/gateway/install.php')
        );
        $this->assertSame(
            '/install',
            InstallerEntryPoint::redirectPath($token, 'POST', 'database', '/install.php')
        );
        $this->assertNull(InstallerEntryPoint::redirectPath('invalid', 'GET', 'database', '/install.php'));

        $entryPoint = file_get_contents(public_path('install.php'));
        $this->assertIsString($entryPoint);
        $this->assertStringContainsString('RENDER_EXTERNAL_URL', $entryPoint);
        $redirectPosition = strpos($entryPoint, 'InstallerEntryPoint::redirectPath');
        $legacyInstallerPosition = strpos($entryPoint, "require __DIR__.'/../install.php';");
        $this->assertNotFalse($redirectPosition);
        $this->assertNotFalse($legacyInstallerPosition);
        $this->assertLessThan($legacyInstallerPosition, $redirectPosition);
    }

    public function test_uninstalled_api_returns_a_generic_service_unavailable_response(): void
    {
        $this->beginInstallation();

        $this->getJson('/api/v1/accounts')
            ->assertStatus(503)
            ->assertExactJson(['message' => 'Application installation is required.']);
    }

    public function test_public_installer_does_not_disclose_or_auto_authorize_setup_token(): void
    {
        $this->beginInstallation();
        $token = app(InstallationManager::class)->ensureSetupToken();
        $this->get(route('install.index'))->assertOk()->assertDontSee($token);
        $this->get(route('install.database'))->assertOk()->assertDontSee($token);
        $this->assertFalse((bool) session('installer.setup_authorized', false));
        $this->post(route('install.database.save'), [
            'db_connection' => 'mysql', 'db_host' => '127.0.0.1', 'db_port' => 3306,
            'db_database' => 'gateway', 'db_username' => 'gateway',
            'app_url' => 'https://gateway.example', 'app_name' => 'Gateway',
            'license_acceptance' => '1',
        ])->assertSessionHasErrors('setup_token');
        $this->get('/install.php?step=database')->assertDontSee($token);
    }

    public function test_render_environment_setup_token_does_not_require_a_private_token_file(): void
    {
        $this->beginInstallation();
        $token = str_repeat('a', 64);
        $tokenPath = storage_path('framework/testing/render-installer-token');
        config([
            'installer.setup_token' => $token,
            'installer.setup_token_path' => $tokenPath,
        ]);
        @unlink($tokenPath);

        $installer = app(InstallationManager::class);
        $installer->ensureSetupState();

        $this->assertFileDoesNotExist($tokenPath);
        $this->assertSame($token, $installer->ensureSetupToken());
        $this->assertTrue($installer->validSetupToken($token));
    }

    public function test_render_environment_setup_token_is_hashed_and_consumed_only_once(): void
    {
        $this->beginInstallation();
        $token = str_repeat('b', 64);
        config(['installer.setup_token' => $token]);
        $installer = app(InstallationManager::class);

        $this->assertTrue($installer->validSetupToken($token));
        $this->assertTrue($installer->consumeSetupToken($token));
        $this->assertDatabaseHas('installer_setup_authorizations', [
            'token_hash' => hash('sha256', $token),
        ]);
        $this->assertFalse($installer->validSetupToken($token));
        $this->assertFalse($installer->consumeSetupToken($token));

        // Rotating the Render secret permits a fresh attempt without removing
        // the audit trail or making the previously consumed token reusable.
        $replacement = str_repeat('c', 64);
        config(['installer.setup_token' => $replacement]);

        $this->assertTrue($installer->validSetupToken($replacement));
        $this->assertTrue($installer->consumeSetupToken($replacement));
        $this->assertDatabaseCount('installer_setup_authorizations', 2);
    }

    public function test_successful_installation_creates_admin_and_disables_installer(): void
    {
        $this->beginInstallation();
        $this->authorizeSetup();

        $this->get(route('install.admin'))->assertOk();
        $this->post(route('install.admin.save'), [
            'name' => 'Initial Admin',
            'email' => 'owner@example.com',
            'password' => 'securepass10',
            'password_confirmation' => 'securepass10',
        ])->assertRedirect(route('install.done'));

        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue(Hash::check('securepass10', $admin->password));
        $this->assertFileExists(config('installer.installed_path'));
        $this->assertFalse(session()->has('installer.setup_authorized'));
        $this->assertFileDoesNotExist(config('installer.in_progress_path'));

        $this->get(route('install.done'))
            ->assertOk()
            ->assertSee('Setup complete')
            ->assertSee('Go to Login');

        $this->get(route('install.index'))->assertRedirect(route('home'));
        $this->get(route('install.done'))->assertRedirect(route('home'));
    }

    public function test_invalid_database_credentials_are_rejected_without_exposure(): void
    {
        $this->beginInstallation();
        $this->authorizeSetup();
        $secret = 'do-not-expose-this-password';
        $installer = Mockery::mock(InstallationManager::class)->makePartial();
        $installer->shouldReceive('testDatabaseConnection')
            ->once()
            ->andThrow(new RuntimeException("Connection failed using {$secret}"));
        $this->app->instance(InstallationManager::class, $installer);
        Log::spy();

        $response = $this
            ->withoutMiddleware(RedirectIfInstalled::class)
            ->from(route('install.database'))
            ->post(route('install.database.save'), [
                'db_connection' => 'mysql',
                'db_host' => '127.0.0.1',
                'db_port' => 3306,
                'db_database' => 'gateway',
                'db_username' => 'gateway',
                'db_password' => $secret,
                'app_url' => 'https://gateway.example',
                'app_name' => 'Gateway',
                'license_acceptance' => '1',
            ]);

        $response->assertRedirect(route('install.database'))
            ->assertSessionHasErrors('db_host')
            ->assertDontSee($secret)
            ->assertSessionMissing('_old_input.db_password');
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($secret): bool {
            $diagnostics = json_encode($context);

            return $message === 'Installer database connection test failed'
                && ($context['failure_kind'] ?? null) === 'database_connection_failed'
                && ($context['exception_type'] ?? null) === RuntimeException::class
                && ! str_contains((string) $diagnostics, $secret);
        });
    }

    public function test_database_authorization_rotates_laravel_session_and_authorizes_installer(): void
    {
        $this->beginInstallation();
        $setupToken = app(InstallationManager::class)->ensureSetupToken();
        $this->withoutMiddleware([RedirectIfInstalled::class, RedirectToInstall::class]);
        $installer = Mockery::mock(InstallationManager::class)->makePartial();
        $installer->shouldReceive('testDatabaseConnection')->once();
        $installer->shouldReceive('writeEnvironment')->once();
        $this->app->instance(InstallationManager::class, $installer);
        $originalSessionId = $this->app['session']->driver()->getId();

        $this->post(route('install.database.save'), [
            'db_connection' => 'mysql',
            'db_host' => '127.0.0.1',
            'db_port' => 3306,
            'db_database' => 'gateway',
            'db_username' => 'gateway',
            'app_url' => 'https://gateway.example',
            'app_name' => 'Gateway',
            'setup_token' => $setupToken,
            'license_acceptance' => '1',
        ])->assertRedirect(route('install.migrate'));

        $this->assertNotSame($originalSessionId, $this->app['session']->driver()->getId());
        $this->assertTrue(session('installer.setup_authorized'));
    }

    public function test_environment_is_written_atomically_with_a_generated_key(): void
    {
        $envPath = tempnam(sys_get_temp_dir(), 'gateway-env-');
        $originalEnvironment = config('app.env');
        $originalKey = config('app.key');
        $originalDebug = config('app.debug');
        $originalUrl = config('app.url');
        $originalSecureCookie = config('session.secure');
        config([
            'installer.env_path' => $envPath,
        ]);

        try {
            app(InstallationManager::class)->writeEnvironment([
                'db_connection' => 'mysql',
                'db_host' => '127.0.0.1',
                'db_port' => 3306,
                'db_database' => 'gateway',
                'db_username' => 'gateway',
                'db_password' => '',
                'app_url' => 'https://gateway.example',
                'app_name' => 'Secure Gateway',
            ]);

            $env = file_get_contents($envPath);
            $this->assertMatchesRegularExpression('/^APP_KEY=base64:[A-Za-z0-9+\/=]+$/m', $env);
            $this->assertStringContainsString('APP_ENV=production', $env);
            $this->assertStringContainsString('APP_DEBUG=false', $env);
            $this->assertStringContainsString('SESSION_SECURE_COOKIE=true', $env);
            $this->assertSame(0600, fileperms($envPath) & 0777);
        } finally {
            config([
                'app.env' => $originalEnvironment,
                'app.key' => $originalKey,
                'app.debug' => $originalDebug,
                'app.url' => $originalUrl,
                'session.secure' => $originalSecureCookie,
            ]);
            @unlink($envPath);
        }
    }

    public function test_sqlite_is_rejected_by_installer(): void
    {
        $this->beginInstallation();
        $this->authorizeSetup();
        $this->withoutMiddleware(RedirectIfInstalled::class)
            ->from(route('install.database'))
            ->post(route('install.database.save'), [
                'db_connection' => 'sqlite',
                'app_url' => 'https://gateway.example',
                'app_name' => 'Gateway',
                'license_acceptance' => '1',
            ])
            ->assertRedirect(route('install.database'))
            ->assertSessionHasErrors('db_connection');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Only MySQL is supported');
        app(InstallationManager::class)->configureDatabase(['db_connection' => 'sqlite']);
    }

    public function test_migration_failure_is_safe_and_can_be_retried(): void
    {
        $this->authorizeSetup();
        Log::spy();
        Artisan::shouldReceive('call')->once()->andThrow(new RuntimeException(
            'SQLSTATE failed for db.internal using very-secret-password'
        ));

        $this->withoutMiddleware(RedirectIfInstalled::class)
            ->postJson(route('install.migrate.run'))
            ->assertStatus(500)
            ->assertJson([
                'success' => false,
                'message' => 'Database migration failed. Check the application logs for details.',
            ])
            ->assertDontSee('db.internal')
            ->assertDontSee('very-secret-password');

        $this->assertFalse(config('installer.completed', false));
        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) {
            $logged = $message.json_encode($context);

            return ! str_contains($logged, 'db.internal')
                && ! str_contains($logged, 'very-secret-password');
        });
    }

    public function test_existing_marker_blocks_duplicate_installation(): void
    {
        $this->get(route('install.index'))->assertRedirect(route('home'));
        $this->post(route('install.admin.save'), [
            'name' => 'Attacker',
            'email' => 'attacker@example.com',
            'password' => 'attackerpass10',
            'password_confirmation' => 'attackerpass10',
        ])->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['email' => 'attacker@example.com']);
    }

    public function test_existing_admin_blocks_reinstall_when_marker_is_deleted(): void
    {
        $this->beginInstallation();
        User::create([
            'name' => 'Existing Admin',
            'email' => 'existing@example.com',
            'password' => 'securepass10',
            'role' => 'admin',
        ]);

        $this->get(route('install.index'))->assertRedirect(route('home'));
        $this->get('/')->assertOk();
    }

    public function test_incomplete_installation_can_resume_after_migrations(): void
    {
        $this->beginInstallation();
        $this->authorizeSetup();

        $this->get(route('install.admin'))
            ->assertOk()
            ->assertSee('Create your admin account');

        $this->get('/dashboard')->assertRedirect(route('install.index'));
    }

    public function test_incomplete_migrations_prevent_admin_creation(): void
    {
        $this->beginInstallation();
        $this->authorizeSetup();

        // Delete the last migration record to simulate an interrupted or partial migration
        $lastMigration = DB::table('migrations')->orderByDesc('id')->first();
        $this->assertNotNull($lastMigration);
        DB::table('migrations')->where('id', $lastMigration->id)->delete();

        $this->assertFalse(app(InstallationManager::class)->databaseIsMigrated());

        $this->get(route('install.admin'))
            ->assertRedirect(route('install.migrate'))
            ->assertSessionHasErrors('database');

        $this->post(route('install.admin.save'), [
            'name' => 'Sneaky Admin',
            'email' => 'sneaky@example.com',
            'password' => 'securepass10',
            'password_confirmation' => 'securepass10',
        ])
            ->assertRedirect(route('install.migrate'))
            ->assertSessionHasErrors('database');

        $this->assertDatabaseMissing('users', ['email' => 'sneaky@example.com']);
    }

    public function test_missing_required_table_prevents_admin_creation(): void
    {
        $this->beginInstallation();
        $this->authorizeSetup();

        Schema::dropIfExists('installation_guards');
        $this->assertFalse(app(InstallationManager::class)->databaseIsMigrated());

        $this->get(route('install.admin'))
            ->assertRedirect(route('install.migrate'))
            ->assertSessionHasErrors('database');
    }

    public function test_sequential_admin_creation_cannot_duplicate_or_replace_existing_admin(): void
    {
        $this->beginInstallation();
        $this->authorizeSetup();

        // Step 1: Create initial admin
        $this->post(route('install.admin.save'), [
            'name' => 'First Admin',
            'email' => 'admin1@example.com',
            'password' => 'securepass10',
            'password_confirmation' => 'securepass10',
        ])->assertRedirect(route('install.done'));

        $this->assertDatabaseHas('users', ['email' => 'admin1@example.com', 'role' => 'admin']);
        $this->assertDatabaseHas('installation_guards', ['name' => 'primary_admin']);

        // Step 2: Attempting to create a second admin sequential request when installed file is removed
        $this->beginInstallation();

        $this->withoutMiddleware(RedirectIfInstalled::class)
            ->post(route('install.admin.save'), [
                'name' => 'Second Admin',
                'email' => 'admin2@example.com',
                'password' => 'securepass10',
                'password_confirmation' => 'securepass10',
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'admin2@example.com']);
        $this->assertSame(1, User::where('role', 'admin')->count());
    }

    public function test_concurrent_admin_creation_is_serialized_and_rejected_by_database_guard(): void
    {
        $this->beginInstallation();
        $this->authorizeSetup();

        // Simulate another concurrent process acquiring the database guard first
        DB::table('installation_guards')->insert([
            'name' => 'primary_admin',
            'created_at' => now(),
        ]);

        $this->withoutMiddleware(RedirectIfInstalled::class)
            ->post(route('install.admin.save'), [
                'name' => 'Racing Admin',
                'email' => 'racing@example.com',
                'password' => 'securepass10',
                'password_confirmation' => 'securepass10',
            ])
            ->assertStatus(409);

        $this->assertDatabaseMissing('users', ['email' => 'racing@example.com']);
        $this->assertSame(0, User::where('role', 'admin')->count());
    }

    public function test_env_value_safely_escapes_dollars_quotes_and_special_characters(): void
    {
        $installer = app(InstallationManager::class);

        // Ordinary passwords
        $this->assertSame('"simpleSecret123"', $installer->envValue('simpleSecret123'));

        // Passwords containing $
        $this->assertSame('"P@\$w0rd"', $installer->envValue('P@$w0rd'));
        $this->assertSame('"P@\$\$w0rd"', $installer->envValue('P@$$w0rd'));
        $this->assertSame('"\$"', $installer->envValue('$'));
        $this->assertSame('"\$\$\$"', $installer->envValue('$$$'));

        // Passwords containing ${VAR}
        $this->assertSame('"P@\${APP_NAME}w0rd"', $installer->envValue('P@${APP_NAME}w0rd'));
        $this->assertSame('"\${DB_DATABASE}"', $installer->envValue('${DB_DATABASE}'));

        // Backslashes and double quotes
        $this->assertSame('"secret\"with\"quotes"', $installer->envValue('secret"with"quotes'));
        $this->assertSame('"pass\\\\word"', $installer->envValue('pass\\word'));
        $this->assertSame('"\\\\\"quoted\\\\\""', $installer->envValue('\\"quoted\\"'));

        // Empty and special-character values
        $this->assertSame('""', $installer->envValue(''));
        $this->assertSame('"!@#%^&*()_+-=[]{}|;:,.<>?/~`"', $installer->envValue('!@#%^&*()_+-=[]{}|;:,.<>?/~`'));
        $this->assertSame('"   "', $installer->envValue('   '));
    }

    public function test_environment_writer_roundtrips_complex_passwords_without_variable_interpolation(): void
    {
        $installer = app(InstallationManager::class);
        $tempEnv = tempnam(sys_get_temp_dir(), 'gateway_test_env_');
        $originalEnvPath = config('installer.env_path');
        $originalEnvironment = config('app.env');
        $originalKey = config('app.key');
        $originalDebug = config('app.debug');
        $originalUrl = config('app.url');
        $originalSecureCookie = config('session.secure');
        config(['installer.env_path' => $tempEnv]);

        $testPasswords = [
            'ordinary' => 'MySecretPass123',
            'single_dollar' => 'P@$w0rd',
            'double_dollar' => 'P@$$w0rd',
            'dollar_brace' => 'P@${APP_NAME}w0rd',
            'quotes_and_slashes' => 'pass\\"word\\"with\\slashes',
            'empty' => '',
            'special' => '!@#%^&*()_+-=[]{}|;:,.<>?/~`',
        ];

        try {
            foreach ($testPasswords as $case => $rawPassword) {
                $installer->writeEnvironment([
                    'db_connection' => 'mysql',
                    'db_host' => '127.0.0.1',
                    'db_port' => 3306,
                    'db_database' => 'gateway_db',
                    'db_username' => 'gateway_user',
                    'db_password' => $rawPassword,
                    'app_name' => 'InterpolationTestApp',
                    'app_url' => 'https://gateway.example',
                ]);

                $envContent = file_get_contents($tempEnv);

                // Parse with Dotenv using an isolated in-memory repository to prevent mutating global $_ENV
                $repo = RepositoryBuilder::createWithNoAdapters()
                    ->addAdapter(ArrayAdapter::class)
                    ->make();
                $entries = (new Parser)->parse($envContent);
                (new Loader)->load($repo, $entries);

                $loadedPassword = $repo->get('DB_PASSWORD');
                $this->assertSame(
                    $rawPassword,
                    $loadedPassword,
                    "Failed to round-trip password in case [{$case}]. Expected [{$rawPassword}], got [{$loadedPassword}]."
                );
            }
        } finally {
            config([
                'installer.env_path' => $originalEnvPath,
                'app.env' => $originalEnvironment,
                'app.key' => $originalKey,
                'app.debug' => $originalDebug,
                'app.url' => $originalUrl,
                'session.secure' => $originalSecureCookie,
            ]);
            @unlink($tempEnv);
        }
    }

    public function test_installer_replaces_placeholder_node_id_with_cryptographic_id(): void
    {
        $installer = app(InstallationManager::class);
        $tempEnv = tempnam(sys_get_temp_dir(), 'env_node_test_');
        $originalEnvPath = config('installer.env_path');
        $originalNodeId = config('gateway.verification_node_id');
        $originalAppEnv = app()['env'];

        config(['installer.env_path' => $tempEnv]);

        try {
            // Write environment using standard .env.example template containing change-me-unique-node-id
            $installer->writeEnvironment([
                'db_connection' => 'mysql',
                'db_host' => '127.0.0.1',
                'db_port' => 3306,
                'db_database' => 'test_db',
                'db_username' => 'test_user',
                'db_password' => 'secret',
                'app_name' => 'GatewayNodeTest',
                'app_url' => 'https://gateway.example',
            ]);

            $envContent = file_get_contents($tempEnv);
            $this->assertStringNotContainsString('change-me-unique-node-id', $envContent);

            preg_match('/^GATEWAY_VERIFICATION_NODE_ID="(.*)"$/m', $envContent, $matches);
            $this->assertNotEmpty($matches[1]);
            $generatedNodeId = $matches[1];

            // Must be a 32-character hexadecimal string
            $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $generatedNodeId);
            $this->assertFalse($installer->isPlaceholderNodeId($generatedNodeId));

            // Verify production validation accepts the generated node ID
            $this->app->detectEnvironment(fn () => 'production');
            config(['gateway.verification_node_id' => $generatedNodeId]);
            $nodeIdentity = app(VerificationNodeIdentity::class);
            $this->assertSame($generatedNodeId, $nodeIdentity->nodeId());
        } finally {
            $this->app->detectEnvironment(fn () => $originalAppEnv);
            config([
                'installer.env_path' => $originalEnvPath,
                'gateway.verification_node_id' => $originalNodeId,
            ]);
            @unlink($tempEnv);
        }
    }

    public function test_installer_preserves_explicit_valid_verification_node_id(): void
    {
        $installer = app(InstallationManager::class);
        $tempEnv = tempnam(sys_get_temp_dir(), 'env_node_explicit_');
        $originalEnvPath = config('installer.env_path');
        $originalNodeId = config('gateway.verification_node_id');

        config(['installer.env_path' => $tempEnv]);

        try {
            $explicitNodeId = 'cpanel-staging-cluster-01';

            $installer->writeEnvironment([
                'db_connection' => 'mysql',
                'db_host' => '127.0.0.1',
                'db_port' => 3306,
                'db_database' => 'test_db',
                'db_username' => 'test_user',
                'db_password' => 'secret',
                'app_name' => 'GatewayNodeTest',
                'app_url' => 'https://gateway.example',
                'verification_node_id' => $explicitNodeId,
            ]);

            $envContent = file_get_contents($tempEnv);
            $this->assertStringContainsString('GATEWAY_VERIFICATION_NODE_ID="'.$explicitNodeId.'"', $envContent);
            $this->assertSame($explicitNodeId, config('gateway.verification_node_id'));
        } finally {
            config([
                'installer.env_path' => $originalEnvPath,
                'gateway.verification_node_id' => $originalNodeId,
            ]);
            @unlink($tempEnv);
        }
    }
}
