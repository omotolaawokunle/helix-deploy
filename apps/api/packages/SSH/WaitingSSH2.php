<?php

declare(strict_types=1);

namespace App\Packages\SSH;

use phpseclib3\Net\SSH2;

/**
 * Lets the caller do something every second while a command prints nothing. phpseclib only
 * gives control back when there is output.
 */
class WaitingSSH2 extends SSH2
{
    private const INTERVAL_SECONDS = 1.0;

    /** @var (callable(): void)|null */
    private $onWait = null;

    /**
     * @param  (callable(): void)|null  $onWait  May throw, which ends exec().
     */
    public function onWait(?callable $onWait): void
    {
        $this->onWait = $onWait;
    }

    /**
     * @param  int  $client_channel
     * @param  bool  $skip_extended
     */
    protected function get_channel_packet($client_channel, $skip_extended = false)
    {
        if ($this->onWait === null) {
            return parent::get_channel_packet($client_channel, $skip_extended);
        }

        // phpseclib counts curTimeout down over the whole command. 0 means no limit.
        $limited = $this->curTimeout > 0;
        $left = (float) $this->curTimeout;

        while (true) {
            $slice = $limited ? min(self::INTERVAL_SECONDS, $left) : self::INTERVAL_SECONDS;
            $this->curTimeout = $slice;
            $this->is_timeout = false;

            $packet = parent::get_channel_packet($client_channel, $skip_extended);

            $left -= $slice - $this->curTimeout;
            $this->curTimeout = $limited ? $left : 0;

            if (! $this->is_timeout || ($limited && $left <= 0)) {
                return $packet;
            }

            ($this->onWait)();
        }
    }
}
