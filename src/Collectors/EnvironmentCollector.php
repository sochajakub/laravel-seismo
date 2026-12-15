<?php

declare(strict_types=1);

namespace Verti\Seismo\Collectors;

use Illuminate\Contracts\Foundation\Application;
use Verti\Seismo\Data\EnvironmentData;
use Verti\Seismo\Data\SeismoConfig;

final class EnvironmentCollector
{
    /** @var array<string, string|null> */
    private array $versionCache = [];

    public function __construct(
        private readonly Application $app,
    ) {}

    public function collect(SeismoConfig $config, string $source, bool $includePeakMemory = true): EnvironmentData
    {
        return new EnvironmentData(
            appVersion: $this->resolveAppVersion($config->versionFile),
            runtime: $this->resolveRuntime($source),
            peakMemoryMb: $includePeakMemory ? round(memory_get_peak_usage(true) / 1048576, 1) : null,
        );
    }

    public function clearVersionCache(): void
    {
        $this->versionCache = [];
    }

    private function resolveAppVersion(?string $versionFile): ?string
    {
        if ($versionFile === null || $versionFile === '') {
            return null;
        }

        $path = str_starts_with($versionFile, '/')
            ? $versionFile
            : $this->app->basePath($versionFile);

        if (array_key_exists($path, $this->versionCache)) {
            return $this->versionCache[$path];
        }

        if (! is_file($path) || ! is_readable($path)) {
            return $this->versionCache[$path] = null;
        }

        $contents = @file_get_contents($path);

        if (! is_string($contents)) {
            return $this->versionCache[$path] = null;
        }

        $version = trim($contents);

        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/', $version) !== 1) {
            return $this->versionCache[$path] = null;
        }

        return $this->versionCache[$path] = $version;
    }

    private function resolveRuntime(string $source): string
    {
        return 'PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.' · '.$this->detectSapiLabel($source);
    }

    private function detectSapiLabel(string $source): string
    {
        if (function_exists('frankenphp_handle_request') || ! empty($_SERVER['FRANKENPHP_VERSION'])) {
            return 'FrankenPHP';
        }

        if (PHP_SAPI === 'fpm-fcgi') {
            return 'FPM';
        }

        if ($source === 'QUEUE' || $this->isHorizonProcess()) {
            return 'Horizon';
        }

        return 'CLI';
    }

    private function isHorizonProcess(): bool
    {
        $argv = $_SERVER['argv'] ?? [];

        if (! is_array($argv)) {
            return false;
        }

        foreach ($argv as $arg) {
            if (is_string($arg) && str_contains($arg, 'horizon:work')) {
                return true;
            }
        }

        return false;
    }
}
