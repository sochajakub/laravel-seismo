<?php

declare(strict_types=1);

namespace Verti\Seismo\Collectors;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Throwable;
use Verti\Seismo\Data\ExceptionData;
use Verti\Seismo\Data\PreviousExceptionData;
use Verti\Seismo\Data\SeismoConfig;
use Verti\Seismo\Data\StackFrame;
use Verti\Seismo\Support\Scrubber;

final class ExceptionCollector
{
    private const int MAX_FRAMES = 40;

    private const int SNIPPET_RADIUS = 4;

    private const int MAX_MESSAGE_BYTES = 4096;

    private const int MAX_SNIPPET_LINE_BYTES = 512;

    public function __construct(
        private readonly Application $app,
        private readonly Scrubber $scrubber,
    ) {}

    public function collect(Throwable $exception, ?SeismoConfig $config = null): ExceptionData
    {
        $basePath = rtrim($this->app->basePath(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $rawFile = $exception->getFile();
        $relFile = $this->relativizePath($rawFile, $basePath);
        $line = $exception->getLine();

        $trace = $exception->getTrace();
        $frames = [];

        $firstTrace = $trace[0] ?? [];
        $firstClass = isset($firstTrace['class']) && is_string($firstTrace['class']) ? $firstTrace['class'] : null;
        $firstFunction = isset($firstTrace['function']) && is_string($firstTrace['function']) ? $firstTrace['function'] : '{main}';

        $frames[] = $this->buildFrame(
            absoluteFile: $rawFile,
            relativeFile: $relFile,
            line: $line,
            class: $firstClass,
            function: $firstFunction,
        );

        foreach ($trace as $index => $entry) {
            if (count($frames) >= self::MAX_FRAMES) {
                break;
            }

            if (! isset($entry['file'], $entry['line']) || ! is_string($entry['file']) || ! is_int($entry['line'])) {
                continue;
            }

            $nextEntry = $trace[$index + 1] ?? [];
            $frameClass = isset($nextEntry['class']) && is_string($nextEntry['class']) ? $nextEntry['class'] : null;
            $frameFunction = isset($nextEntry['function']) && is_string($nextEntry['function']) ? $nextEntry['function'] : '{main}';

            $frames[] = $this->buildFrame(
                absoluteFile: $entry['file'],
                relativeFile: $this->relativizePath($entry['file'], $basePath),
                line: $entry['line'],
                class: $frameClass,
                function: $frameFunction,
            );
        }

        $includeQueryBindings = $config?->queryBindings ?? false;
        $previous = ($config?->includePreviousExceptions ?? false)
            ? $this->collectPreviousChain($exception, $basePath, $includeQueryBindings, $config->maxPreviousExceptionDepth)
            : [];

        return new ExceptionData(
            class: $exception::class,
            message: $this->scrubber->truncateString(
                self::sanitizeExceptionMessage($exception, $includeQueryBindings),
                self::MAX_MESSAGE_BYTES,
            ),
            code: is_int($exception->getCode()) ? $exception->getCode() : (int) $exception->getCode(),
            file: $relFile,
            line: $line,
            frames: $frames,
            previous: $previous,
        );
    }

    /**
     * @return list<PreviousExceptionData>
     */
    private function collectPreviousChain(
        Throwable $exception,
        string $basePath,
        bool $includeQueryBindings,
        int $maxDepth,
    ): array {
        $chain = [];
        $seen = [spl_object_id($exception) => true];
        $current = $exception->getPrevious();

        while ($current !== null && count($chain) < $maxDepth) {
            $id = spl_object_id($current);

            if (isset($seen[$id])) {
                break;
            }

            $seen[$id] = true;

            $chain[] = new PreviousExceptionData(
                class: $current::class,
                message: $this->scrubber->truncateString(
                    self::sanitizeExceptionMessage($current, $includeQueryBindings),
                    self::MAX_MESSAGE_BYTES,
                ),
                code: is_int($current->getCode()) ? $current->getCode() : (int) $current->getCode(),
                file: $this->relativizePath($current->getFile(), $basePath),
                line: $current->getLine(),
            );

            $current = $current->getPrevious();
        }

        return $chain;
    }

    public static function sanitizeExceptionMessage(Throwable $exception, bool $includeQueryBindings = false): string
    {
        if (! $includeQueryBindings && $exception instanceof QueryException) {
            $pdoMessage = $exception->getPrevious()?->getMessage() ?? 'Database query failed';

            return sprintf('%s (SQL: %s)', $pdoMessage, $exception->getSql());
        }

        return $exception->getMessage();
    }

    private function buildFrame(
        string $absoluteFile,
        string $relativeFile,
        int $line,
        ?string $class,
        string $function,
    ): StackFrame {
        $isVendor = str_starts_with($relativeFile, 'vendor/') || str_contains($relativeFile, '/vendor/');

        return new StackFrame(
            file: $relativeFile,
            line: $line,
            class: $class,
            function: $function,
            isVendor: $isVendor,
            codeSnippet: $isVendor ? null : $this->readCodeSnippet($absoluteFile, $line),
        );
    }

    private function relativizePath(string $file, string $basePath): string
    {
        $normalizedFile = str_replace('\\', '/', $file);
        $normalizedBase = str_replace('\\', '/', $basePath);

        if (str_starts_with($normalizedFile, $normalizedBase)) {
            return substr($normalizedFile, strlen($normalizedBase));
        }

        return ltrim($normalizedFile, '/');
    }

    /**
     * @return array<string, string>|null
     */
    private function readCodeSnippet(string $file, int $line): ?array
    {
        if ($line < 1 || ! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES);

        if (! is_array($lines) || $lines === []) {
            return null;
        }

        $totalLines = count($lines);
        $start = max(1, $line - self::SNIPPET_RADIUS);
        $end = min($totalLines, $line + self::SNIPPET_RADIUS);

        $snippet = [];

        for ($i = $start; $i <= $end; $i++) {
            $snippet[(string) $i] = $this->scrubber->truncateString($lines[$i - 1], self::MAX_SNIPPET_LINE_BYTES);
        }

        return $snippet !== [] ? $snippet : null;
    }
}
