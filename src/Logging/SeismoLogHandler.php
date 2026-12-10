<?php

declare(strict_types=1);

namespace Verti\Seismo\Logging;

use Illuminate\Container\Container;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Verti\Seismo\SeismoClient;

final class SeismoLogHandler extends AbstractProcessingHandler
{
    public function __construct(
        private readonly SeismoClient $fallbackClient,
        int|string|Level $level = Level::Info,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        $container = Container::getInstance();
        $client = $container->bound(SeismoClient::class)
            ? $container->make(SeismoClient::class)
            : $this->fallbackClient;

        if ($client->isLoggingInternal()) {
            return;
        }

        $client->log(
            level: $record->level->getName(),
            message: $record->message,
            context: $record->context,
        );
    }
}
