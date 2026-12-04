<?php
return [
    'redis_consumer_fast' => [
        'handler' => Thb\Rabbitmq\Process\Consumer::class,
        'count' => env('FAST_COUNT', 4),
        // CoroutineClient 非阻塞，必须 Fiber
        'eventLoop' => \Workerman\Events\Fiber::class,
        'constructor' => [
            // 消费者类目录（递归扫描，须继承 Thb\Rabbitmq\Consumer）
            'consumer_dir' => app_path() . '/queue/rabbitmq/fast',
            // 可选：只消费该连接；空=目录内全部（多连接时仅启动第一个）
            'connection' => 'default',
            // prefetch=1：处理完一条再取下一条
            'prefetch' => 1,
        ],
    ],
    'redis_consumer_slow' => [
        'handler' => Thb\Rabbitmq\Process\Consumer::class,
        'count' => 1,
        // CoroutineClient 非阻塞，必须 Fiber
        'eventLoop' => \Workerman\Events\Fiber::class,
        'constructor' => [
            // 消费者类目录（递归扫描，须继承 Thb\Rabbitmq\Consumer）
            'consumer_dir' => app_path() . '/queue/rabbitmq/slow',
            // 可选：只消费该连接；空=目录内全部（多连接时仅启动第一个）
            'connection' => 'default',
            // prefetch=1：处理完一条再取下一条
            'prefetch' => 1,
        ],
    ],
    'redis_consumer_crontab' => [
        'handler' => Thb\Rabbitmq\Process\Consumer::class,
        'count' => env('CRONTAB_COUNT', 1),
        // CoroutineClient 非阻塞，必须 Fiber
        'eventLoop' => \Workerman\Events\Fiber::class,
        'constructor' => [
            // 消费者类目录（递归扫描，须继承 Thb\Rabbitmq\Consumer）
            'consumer_dir' => app_path() . '/queue/rabbitmq/crontab',
            // 可选：只消费该连接；空=目录内全部（多连接时仅启动第一个）
            'connection' => 'default',
            // prefetch=1：处理完一条再取下一条
            'prefetch' => 1,
        ],
    ],
];
