<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

class CronController extends Controller
{
    /**
     * Run Laravel's due scheduler tasks and a bounded database queue pass.
     *
     * Commands run as separate CLI processes so queue timeouts and signal
     * handling work correctly instead of executing a worker inside Apache.
     * The route has no user-controlled command input.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $expected = (string) config('gateway.cron_secret', '');
        $provided = (string) ($request->bearerToken() ?? '');

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            // Do not disclose the existence of this internal endpoint.
            return response()->json(['ok' => false], 404)->header('Cache-Control', 'no-store');
        }

        try {
            $lock = Cache::lock('gateway:render:cron-runner', 110);

            if (! $lock->get()) {
                return response()->json([
                    'ok' => true,
                    'status' => 'already_running',
                ], 202)->header('Cache-Control', 'no-store');
            }

            $startedAt = hrtime(true);

            try {
                $scheduler = new Process([
                    PHP_BINARY,
                    base_path('artisan'),
                    'schedule:run',
                    '--no-interaction',
                ]);
                $scheduler->setTimeout(65);
                $scheduler->run();

                if (! $scheduler->isSuccessful()) {
                    Log::error('Render cron scheduler process failed', [
                        'exit_code' => $scheduler->getExitCode(),
                    ]);

                    return response()->json([
                        'ok' => false,
                        'status' => 'scheduler_failed',
                    ], 503)->header('Cache-Control', 'no-store');
                }

                // Keep each HTTP invocation bounded for Render Free's small
                // instance. More queued jobs are picked up by the next minute.
                $queue = new Process([
                    PHP_BINARY,
                    base_path('artisan'),
                    'queue:work',
                    'database',
                    '--queue=default',
                    '--stop-when-empty',
                    '--max-time=20',
                    '--max-jobs=10',
                    '--tries=6',
                    '--timeout=12',
                    '--memory=80',
                    '--sleep=1',
                    '--no-interaction',
                ]);
                $queue->setTimeout(25);
                $queue->run();

                $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

                if (! $queue->isSuccessful()) {
                    Log::error('Render cron queue process failed', [
                        'exit_code' => $queue->getExitCode(),
                        'duration_ms' => $durationMs,
                    ]);

                    return response()->json([
                        'ok' => false,
                        'status' => 'queue_failed',
                    ], 503)->header('Cache-Control', 'no-store');
                }

                return response()->json([
                    'ok' => true,
                    'status' => 'completed',
                    'duration_ms' => $durationMs,
                ])->header('Cache-Control', 'no-store');
            } finally {
                $lock->release();
            }
        } catch (Throwable $exception) {
            Log::error('Render cron runner failed', [
                'exception_type' => get_class($exception),
            ]);

            return response()->json([
                'ok' => false,
                'status' => 'runner_failed',
            ], 503)->header('Cache-Control', 'no-store');
        }
    }
}
