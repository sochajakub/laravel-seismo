<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class PreviousExceptionData
{
    public function __construct(
        public string $class,
        public string $message,
        public int $code,
        public string $file,
        public int $line,
    ) {}

    /**
     * @return array{
     *     class: string,
     *     message: string,
     *     code: int,
     *     file: string,
     *     line: int
     * }
     */
    public function toArray(): array
    {
        return [
            'class' => $this->class,
            'message' => $this->message,
            'code' => $this->code,
            'file' => $this->file,
            'line' => $this->line,
        ];
    }
}
