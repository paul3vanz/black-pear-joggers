<?php
return [
    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that gets used when writing
    | messages to the logs. The name specified in this option should match
    | one of the channels defined in the "channels" configuration array.
    |
    */
    'default' => env('LOG_CHANNEL', 'stack'),
    /*
    |--------------------------------------------------------------------------
    | Deprecation Log Channel
    |--------------------------------------------------------------------------
    |
    | PHP deprecation notices are sent to this channel. It is muted ("null")
    | because the host's newer PHP version raises many of them from vendor code
    | and each one would otherwise hit the db and Slack channels, and fail with
    | "Log [deprecations] is not defined" when no channel exists. Set
    | LOG_DEPRECATIONS_CHANNEL=single (or daily) in the env to see them again.
    |
    */
    'deprecations' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Out of
    | the box, Laravel uses the Monolog PHP logging library. This gives
    | you a variety of powerful log handlers / formatters to utilize.
    |
    | Available Drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "custom", "stack"
    |
    */
    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'channels' => ['db', 'slackInfo', 'slackErrors'],
        ],
        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/lumen.log'),
            'level' => 'debug',
        ],
        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/lumen.log'),
            'level' => 'debug',
            'days' => 7,
        ],
        'slackInfo' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL_INFO'),
            'username' => 'BPJ Website Logging',
            'emoji' => ':running:',
            'level' => 'debug',
        ],
        'slackErrors' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL_ERRORS'),
            'username' => 'BPJ Website Error',
            'emoji' => ':boom:',
            'level' => 'error',
        ],
        'slackAwardClaims' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL_AWARD_CLAIMS'),
            'username' => 'Award Claim Submitted',
            'emoji' => ':trophy:',
            'level' => 'info',
        ],
        'null' => [
            'driver' => 'monolog',
            'handler' => Monolog\Handler\NullHandler::class,
        ],
        'syslog' => [
            'driver' => 'syslog',
            'level' => 'debug',
        ],
        'errorlog' => [
            'driver' => 'errorlog',
            'level' => 'debug',
        ],
        'db' => [
            'driver' => 'custom',
            'handler' => App\Logging\MySQLLoggingHandler::class,
            'via' => App\Logging\MySQLCustomLogger::class,
            'level' => 'debug',
        ],
    ],
];
