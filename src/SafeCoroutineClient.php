<?php
declare(strict_types=1);

namespace Thb\Rabbitmq;

use Bunny\ClientStateEnum;
use React\Promise;
use Workerman\RabbitMQ\Clients\CoroutineClient;
use Workerman\Timer;
use Workerman\Worker;

/**
 * 消费进程专用客户端：避免停服析构时 Bunny 触发 Fatal
 *
 * 堆栈根因：
 *   CoroutineClient->__destruct()
 *     → Bunny\Client->__destruct()
 *       → disconnect()->done(无 onRejected)
 *         → 未连接时 Promise::reject → Fatal
 */
class SafeCoroutineClient extends CoroutineClient
{
    /**
     * 不调用 parent::__destruct()（Bunny 的 disconnect()->done() 会 Fatal）
     */
    public function __destruct()
    {
        $this->coroutine = false;
        $this->silentShutdown();
    }

    /**
     * @param int $replyCode
     * @param string $replyText
     * @return Promise\PromiseInterface|mixed
     */
    public function disconnect($replyCode = 0, $replyText = '')
    {
        if ($this->heartbeatTimer) {
            Timer::del($this->heartbeatTimer);
            $this->heartbeatTimer = null;
        }
        if ($this->workerman && Worker::$globalEvent) {
            try {
                Worker::$globalEvent->offReadable($this->getStream());
            } catch (\Throwable) {
            }
        }

        // 未连接时 Bunny 会 reject，配合 ->done() 变 Fatal
        if ($this->state !== ClientStateEnum::CONNECTED
            && $this->state !== ClientStateEnum::DISCONNECTING
        ) {
            return Promise\resolve($this);
        }

        try {
            $ret = parent::disconnect($replyCode, $replyText);
            if ($ret instanceof Promise\PromiseInterface) {
                if (method_exists($ret, 'done')) {
                    $ret->done(static fn () => null, static fn () => null);
                } else {
                    $ret->then(static fn () => null, static fn () => null);
                }
            }
            return $ret;
        } catch (\Throwable) {
            return Promise\resolve($this);
        }
    }

    /**
     * 安全收尾：摘事件循环 / 心跳，标记未连接，关 socket
     */
    public function silentShutdown(): void
    {
        try {
            if ($this->heartbeatTimer) {
                Timer::del($this->heartbeatTimer);
                $this->heartbeatTimer = null;
            }
            if ($this->workerman && Worker::$globalEvent) {
                try {
                    Worker::$globalEvent->offReadable($this->getStream());
                } catch (\Throwable) {
                }
            }
            if ($this->isConnected() || $this->state === ClientStateEnum::DISCONNECTING) {
                $this->state = ClientStateEnum::NOT_CONNECTED;
                try {
                    $this->closeStream();
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }
    }
}
