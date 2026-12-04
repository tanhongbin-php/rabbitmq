<?php
declare(strict_types=1);

namespace Thb\Rabbitmq\Process;

use Bunny\AbstractClient;
use Bunny\Channel;
use Bunny\Message;
use support\Container;
use support\Context;
use support\Log;
use Thb\Rabbitmq\Consumer as BaseConsumer;
use Workerman\RabbitMQ\Client as RabbitmqClient;

/**
 * 扫描消费者目录，订阅 RabbitMQ 队列
 * 使用 workerman/rabbitmq CoroutineClient：非阻塞 onReadable，需 Fiber 事件循环
 * 消费者类须继承 Thb\Rabbitmq\Consumer 并实现 consume
 */
class Consumer
{
    protected string $consumerDir = '';

    /** 仅加载该连接的消费者；空=不限制（多连接时仅启动第一个） */
    protected string $connectionFilter = '';

    /**
     * 通道 prefetch：默认 1 = 经典工作队列，处理完并 ack 后再投递下一条
     */
    protected int $prefetch = 1;

    protected ?AbstractClient $client = null;

    public function __construct(string $consumer_dir = '', string $connection = '', int $prefetch = 1)
    {
        $this->consumerDir = $consumer_dir;
        $this->connectionFilter = $connection;
        $this->prefetch = max(1, $prefetch);
    }

    public function onWorkerStart(): void
    {
        if (!is_dir($this->consumerDir)) {
            echo "Consumer directory {$this->consumerDir} not exists\r\n";
            return;
        }

        $byConnection = [];
        $dirIterator = new \RecursiveDirectoryIterator($this->consumerDir);
        $iterator = new \RecursiveIteratorIterator($dirIterator);
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isDir()) {
                continue;
            }
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // Windows 下统一路径分隔符，避免类名解析失败
            $base = rtrim(str_replace('\\', '/', base_path()), '/');
            $path = str_replace('\\', '/', $file->getPathname());
            if (!str_starts_with($path, $base . '/')) {
                continue;
            }
            $class = str_replace('/', '\\', substr($path, strlen($base) + 1, -4));
            if ($class === '' || !class_exists($class) || !is_a($class, BaseConsumer::class, true)) {
                continue;
            }
            if ((new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            /** @var BaseConsumer $consumer */
            $consumer = Container::get($class);
            $queue = trim((string)($consumer->queue ?? ''));
            if ($queue === '') {
                echo "Consumer {$class} queue not exists\r\n";
                continue;
            }
            $connection = (string)($consumer->connection ?? 'default');
            if ($this->connectionFilter !== '' && $connection !== $this->connectionFilter) {
                continue;
            }
            $prefix = (string)config('plugin.thb.rabbitmq.rabbitmq.' . $connection . '.prefix', '');
            $fullQueue = $prefix . $queue;
            $byConnection[$connection][$fullQueue] = $consumer;
        }

        if ($byConnection === []) {
            echo "No RabbitMQ consumer found in {$this->consumerDir}\r\n";
            return;
        }

        if (count($byConnection) > 1) {
            $names = implode(', ', array_keys($byConnection));
            echo "Warning: multiple RabbitMQ connections [{$names}] in one process; only the first will run. Split consumer_dir or set constructor connection.\r\n";
        }

        $connection = (string)array_key_first($byConnection);
        $queueMap = $byConnection[$connection];
        $config = config('plugin.thb.rabbitmq.rabbitmq.' . $connection, []);
        if ($config === []) {
            echo "RabbitMQ connection [{$connection}] not found\r\n";
            return;
        }

        $options = $config;
        unset($options['prefix']);
        // CoroutineClient 写缓冲出让间隔（毫秒），仅 Fiber/Swoole/Swow 下生效
        $options['interval'] = $options['interval'] ?? [10, 100];

        // 非阻塞：注册 Workerman onReadable，不再死循环 stream_select
        $client = RabbitmqClient::factory($options)->connect();
        $this->client = $client;
        $channel = $client->channel();
        $channel->qos(0, $this->prefetch);
        foreach ($queueMap as $fullQueue => $consumer) {
            $channel->queueDeclare($fullQueue, false, true, false, false, false, []);
            $channel->consume(function (Message $message, Channel $channel, AbstractClient $client) use ($consumer, $fullQueue) {
                try {
                    $data = json_decode($message->content, true);
                    $consumer->consume($data);
                    $channel->ack($message);
                } catch (\Throwable $e) {
                    Log::channel('plugin.thb.rabbitmq.default')->error($e->getMessage(), [
                        'queue' => $fullQueue,
                        'consumer' => $consumer::class,
                        'code' => $e->getCode(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                        'trace' => $e->getTraceAsString(),
                        'body' => $message->content,
                    ]);
                    $channel->ack($message);
                } finally {
                    Context::destroy();
                }
            }, $fullQueue);
        }
        $client->run();
    }

    public function onWorkerStop(): void
    {
        try {
            $this->client?->disconnect();
        } catch (\Throwable) {
            // 停止阶段忽略断开异常
        }
        $this->client = null;
    }
}
