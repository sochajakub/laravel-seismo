<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class ExceptionData
{
    /**
     * @param  list<StackFrame>  $frames
     * @param  list<PreviousExceptionData>  $previous
     */
    public function __construct(
        public string $class,
        public string $message,
        public int $code,
        public string $file,
        public int $line,
        public array $frames,
        public array $previous = [],
    ) {}

    /**
     * @return array{
     *     class: string,
     *     message: string,
     *     code: int,
     *     file: string,
     *     line: int,
     *     frames: list<array<string, mixed>>,
     *     previous?: list<array<string, mixed>>
     * }
     */
    public function toArray(): array
    {
        $data = [
            'class' => $this->class,
            'message' => $this->message,
            'code' => $this->code,
            'file' => $this->file,
            'line' => $this->line,
            'frames' => array_map(
                static fn (StackFrame $frame): array => $frame->toArray(),
                $this->frames,
            ),
        ];

        if ($this->previous !== []) {
            $data['previous'] = array_map(
                static fn (PreviousExceptionData $item): array => $item->toArray(),
                $this->previous,
            );
        }

        return $data;
    }
}
