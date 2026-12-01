<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

/**
 * Runs a short, fixed list of scheduled artisan commands on demand from the admin
 * tools page, and returns what they logged. For when the host's cron is slow to
 * come round or a fetch needs checking without shell access.
 */
class ToolsController extends Controller
{
    /** Request key => artisan command. Only these can be run: never build the command from input. */
    const COMMANDS = [
        'fetch-payments' => 'queue:fetch:payments',
        'fetch-memberships' => 'queue:fetch:memberships',
        'process-registrations' => 'queue:registrations',
    ];

    /** Most log lines returned, so a very chatty run cannot produce a huge response. */
    const MAX_LOG_LINES = 500;

    /**
     * @OA\Post(
     *   tags={"Tools"},
     *   path="/tools/commands/{command}",
     *   summary="Run a scheduled command now and return its output and log lines",
     *   security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="command", in="path", required=true, @OA\Schema(type="string", enum={"fetch-payments","fetch-memberships","process-registrations"})),
     *   @OA\Response(response=200, description="The command ran (see exitCode and error)"),
     *   @OA\Response(response=403, description="Forbidden"),
     *   @OA\Response(response=404, description="Unknown command"),
     * )
     */
    public function run(Request $request, string $command)
    {
        // Returned by hand: this app's exception handler turns abort(403) into a 500.
        if (!Gate::allows('athletes:admin')) {
            return response()->json(['error' => 'forbidden', 'message' => 'You do not have permission to run this.'], 403);
        }

        $commands = config('tools.commands', self::COMMANDS);

        if (!isset($commands[$command])) {
            return response()->json([
                'error' => 'unknown_command',
                'message' => 'Unknown command.',
                'available' => array_keys($commands),
            ], 404);
        }

        // A full fetch makes hundreds of writes; do not let the web server's default limit cut it short.
        set_time_limit(300);

        $lines = [];
        $dropped = 0;
        $deprecations = 0;
        $capturing = true;

        $listener = function (MessageLogged $event) use (&$lines, &$dropped, &$deprecations, &$capturing) {
            if (!$capturing) {
                return;
            }

            // PHP deprecation notices (mostly from vendor code on a newer PHP) are logged as
            // "<message> in <file> on line <n>". They bury the real output, so count them instead.
            if ($event->level === 'warning' && preg_match('/ in .+ on line \d+$/', $event->message)) {
                $deprecations++;
                return;
            }

            if (count($lines) >= self::MAX_LOG_LINES) {
                $dropped++;
                return;
            }

            $lines[] = [
                'level' => $event->level,
                'message' => $event->message,
                'context' => $event->context ?: null,
            ];
        };

        Event::listen(MessageLogged::class, $listener);

        $started = microtime(true);
        $exitCode = null;
        $output = '';
        $error = null;

        try {
            $exitCode = Artisan::call($commands[$command]);
            $output = Artisan::output();
        } catch (\Throwable $e) {
            // The exception handler would turn this into an empty 500, which is no use here.
            $error = get_class($e) . ': ' . $e->getMessage();
        } finally {
            // There is no way to remove one closure from the dispatcher, so just stop it capturing.
            $capturing = false;
        }

        return response()->json([
            'command' => $commands[$command],
            'exitCode' => $exitCode,
            'output' => $output,
            'error' => $error,
            'log' => $lines,
            'logDropped' => $dropped,
            'deprecationsHidden' => $deprecations,
            'durationMs' => (int) round((microtime(true) - $started) * 1000),
        ]);
    }
}
