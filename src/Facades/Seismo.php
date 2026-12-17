<?php

declare(strict_types=1);

namespace Verti\Seismo\Facades;

use Illuminate\Support\Facades\Facade;
use Throwable;
use Verti\Seismo\SeismoClient;

/**
 * @method static void report(Throwable $exception, array<string, mixed> $context = [])
 * @method static void log(string $level, string $message, array<string, mixed> $context = [])
 * @method static void info(string $message, array<string, mixed> $context = [])
 * @method static void warning(string $message, array<string, mixed> $context = [])
 * @method static void error(string $message, array<string, mixed> $context = [])
 * @method static void critical(string $message, array<string, mixed> $context = [])
 * @method static void alert(string $message, array<string, mixed> $context = [])
 * @method static void emergency(string $message, array<string, mixed> $context = [])
 * @method static void addBreadcrumb(string $type, string $message, ?float $durationMs = null)
 * @method static void addContext(array<string, mixed> $context)
 * @method static mixed step(string $label, callable $callback)
 *
 * @see SeismoClient
 */
final class Seismo extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return SeismoClient::class;
    }
}
