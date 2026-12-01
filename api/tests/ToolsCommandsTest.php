<?php

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ToolsEchoCommand extends Command
{
    protected $name = 'test:tools-echo';

    public function handle()
    {
        Log::info('hello from the command', ['urn' => 3755708]);
        Log::warning('something odd');
        trigger_error('an old thing', E_USER_DEPRECATED);
        $this->info('printed output');
    }
}

class ToolsBoomCommand extends Command
{
    protected $name = 'test:tools-boom';

    public function handle()
    {
        Log::info('about to fail');

        throw new RuntimeException('portal login failed');
    }
}

class ToolsCommandsTest extends AppApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The base test auth has no permissions; let a header supply them.
        $this->app['auth']->viaRequest('api', function ($request) {
            return $request->header('X-Test-Sub')
                ? [
                    'sub' => $request->header('X-Test-Sub'),
                    'permissions' => array_filter(explode(',', (string) $request->header('X-Test-Permissions'))),
                ]
                : null;
        });

        // Lumen's kernel has no public way to add a command, and reads this list when it first builds Artisan.
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $commands = new ReflectionProperty($kernel, 'commands');
        $commands->setAccessible(true);
        $commands->setValue($kernel, array_merge($commands->getValue($kernel), [ToolsEchoCommand::class, ToolsBoomCommand::class]));

        config(['tools.commands' => ['echo' => 'test:tools-echo', 'boom' => 'test:tools-boom']]);
    }

    private function run_(string $command, ?string $sub = 'admin|1', string $permissions = 'athletes:admin'): array
    {
        $this->app['auth']->forgetGuards();

        $headers = $sub ? ['X-Test-Sub' => $sub, 'X-Test-Permissions' => $permissions] : [];
        $this->json('POST', "/tools/commands/$command", [], $headers);

        return [$this->response->getStatusCode(), json_decode($this->response->getContent(), true)];
    }

    public function testRequiresAuthentication()
    {
        [$status] = $this->run_('echo', null);

        $this->assertSame(401, $status);
    }

    public function testRequiresTheAdminPermission()
    {
        [$status] = $this->run_('echo', 'member|1', '');
        $this->assertSame(403, $status);

        // A different permission is not enough.
        [$status] = $this->run_('echo', 'member|1', 'members:read');
        $this->assertSame(403, $status);
    }

    public function testAnUnknownCommandIs404AndRunsNothing()
    {
        [$status, $body] = $this->run_('app:cleardown-test-data');

        $this->assertSame(404, $status);
        $this->assertSame('unknown_command', $body['error']);
        $this->assertSame(['echo', 'boom'], $body['available']);
    }

    public function testReturnsTheCommandOutputAndTheLinesItLogged()
    {
        [$status, $body] = $this->run_('echo');

        $this->assertSame(200, $status);
        $this->assertSame('test:tools-echo', $body['command']);
        $this->assertSame(0, $body['exitCode']);
        $this->assertNull($body['error']);
        $this->assertStringContainsString('printed output', $body['output']);
        $this->assertSame([
            ['level' => 'info', 'message' => 'hello from the command', 'context' => ['urn' => 3755708]],
            ['level' => 'warning', 'message' => 'something odd', 'context' => null],
        ], $body['log']);
        $this->assertSame(0, $body['logDropped']);
        // The deprecation is counted, not listed (a newer PHP may add vendor ones, so not an exact count).
        $this->assertGreaterThanOrEqual(1, $body['deprecationsHidden']);
        $this->assertIsInt($body['durationMs']);
    }

    public function testACommandThatThrowsReturnsTheErrorAndWhatItLoggedFirst()
    {
        [$status, $body] = $this->run_('boom');

        $this->assertSame(200, $status);
        $this->assertNull($body['exitCode']);
        $this->assertSame('RuntimeException: portal login failed', $body['error']);
        $this->assertSame('about to fail', $body['log'][0]['message']);
    }

    public function testLogLinesFromOneRunDoNotLeakIntoTheNext()
    {
        $this->run_('echo');
        [, $body] = $this->run_('echo');

        $this->assertCount(2, $body['log']);
    }

    public function testTheRealCommandListIsOnlyTheScheduledFetches()
    {
        config(['tools.commands' => null]);

        $this->assertSame(
            ['queue:fetch:payments', 'queue:fetch:memberships', 'queue:registrations'],
            array_values(\App\Http\Controllers\ToolsController::COMMANDS)
        );
    }
}
