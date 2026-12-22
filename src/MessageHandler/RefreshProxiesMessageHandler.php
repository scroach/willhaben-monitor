<?php

namespace App\MessageHandler;

use App\Message\RefreshProxiesMessage;
use App\Proxy\Refresh\ProxyRefreshRunner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

class RefreshProxiesMessageHandler
{
    public function __construct(
        private readonly ProxyRefreshRunner $runner,
    ) {
    }

    #[AsMessageHandler]
    public function handle(RefreshProxiesMessage $message): void
    {
        $this->runner->run();
    }
}
