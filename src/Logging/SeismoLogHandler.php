<?php

declare(strict_types=1);

namespace Verti\Seismo\Logging;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Verti\Seismo\SeismoClient;

final class SeismoLogHandler extends AbstractProcessingHandler
{
    public function __construct(
        private readonly SeismoClient $client,
        int|string|Level $level = Level::Info,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        if ($this->client->isLoggingInternal()) {
            return;
        }

        $this->client->log(
            level: $record->level->getName(),
            message: $record->message,
            context: $record->context,
        );
    }
}
