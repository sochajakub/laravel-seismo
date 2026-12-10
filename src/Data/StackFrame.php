<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class StackFrame
{
    /**
     * @param  array<string, string>|null  $codeSnippet
     */
    public function __construct(
        public string $file,
        public int $line,
        public ?string $class,
        public string $function,
        public bool $isVendor,
        public ?array $codeSnippet = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'file' => $this->file,
            'line' => $this->line,
            'class' => $this->class ?? '',
            'function' => $this->function,
            'is_vendor' => $this->isVendor,
        ];

        if ($this->codeSnippet !== null && $this->codeSnippet !== []) {
            $data['code_snippet'] = $this->codeSnippet;
        }

        return $data;
    }
}
