<?php

namespace App\\Http\\Controllers\\Internal;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\Artisan;
use Illuminate\\Support\\Facades\\Cache;
use Illuminate\\Support\\Facades\\Log;
use Throwable;

class CronController extends Controller
{
    /**
     * Run Laravel's due scheduler tasks and a bounded database queue pass.
     *
     * This replaces the long-running scheduler/queue processes that Render
     * Free does not provide. The route has no user-controlled command input.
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
                $schedulerExitCode = Artisan::call('schedule:run', [
                    '--no-interaction' => true,
                ]);

                // Keep each HTTP invocation bounded for Render Free's small
                // instance. More queued jobs are picked up by the next minute.
                $queueExitCode = Artisan::call('queue:work', [
                    'connection' => 'database',
                    '--queue' => 'default',
                    '--stop-when-empty' => true,
                    '--max-time' => 20,
                    '--max-jobs' => 10,
                    '--tries' => 6,
                    '--timeout' => 15,
                    '--memory' => 128,
                    '--sleep' => 1,
                    '--no-interaction' => true,
                ]);

                $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

                if ($schedulerExitCode !== 0 || $queueExitCode !== 0) {
                    Log::error('Render cron runner completed with a command failure', [
                        'scheduler_exit_code' => $schedulerExitCode,
                        'queue_exit_code' => $queueExitCode,
                        'duration_ms' => $durationMs,
                    ]);

                    return response()->json([
                        'ok' => false,
                        'status' => 'command_failed',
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
