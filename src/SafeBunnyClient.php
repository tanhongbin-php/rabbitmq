<?php
declare(strict_types=1);

namespace Thb\Rabbitmq;

use Bunny\Client as BunnyClient;
use Bunny\ClientStateEnum;
use React\Promise;

/**
 * 入队用同步客户端：避免停服析构时写 socket / Promise reject 变成 Fatal
 *
 * 堆栈根因：
 *   Bunny\Client->__destruct()
 *     → disconnect() → channelClose → flushWriteBuffer → write()
 *       → Could not write data to socket → Fatal
 */
class SafeBunnyClient extends BunnyClient
{
    /**
     * 不调用 parent::__destruct()（会尝试优雅 disconnect 并写已断开的 socket）
     */
    public function __destruct()
    {
        $this->silentShutdown();
    }

    /**
     * @param int $replyCode
     * @param string $replyText
     * @return Promise\PromiseInterface|mixed
     */
    public function disconnect($replyCode = 0, $replyText = '')
    {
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
            $this->silentShutdown();
            return Promise\resolve($this);
        }
    }

    /**
     * 安全收尾：标未连接并关 socket，不做 channelClose 写包
     */
    public function silentShutdown(): void
    {
        try {
            $this->channels = [];
            if ($this->isConnected()
                || $this->state === ClientStateEnum::DISCONNECTING
                || $this->state === ClientStateEnum::ERROR
            ) {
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
