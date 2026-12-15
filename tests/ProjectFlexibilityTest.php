<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Verti\Seismo\Collectors\EnvironmentCollector;
use Verti\Seismo\Facades\Seismo;

final class ProjectFlexibilityTest extends TestCase
{
    public function test_missing_version_file_omits_app_version_key(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        config()->set('seismo.version_file', '/non-existent-path/current-version');
        $this->app->make(EnvironmentCollector::class)->clearVersionCache();

        Seismo::report(new RuntimeException('No version file'));

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        $body = json_decode($recorded[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('app_version', $body['environment']);
        $this->assertSame('CLI', $body['source']);
        $this->assertArrayNotHasKey('request', $body);
    }

    public function test_invalid_version_file_content_omits_app_version_key(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $versionFile = sys_get_temp_dir().'/seismo-invalid-version-'.uniqid();
        file_put_contents($versionFile, 'not-a-semver');
        config()->set('seismo.version_file', $versionFile);
        $this->app->make(EnvironmentCollector::class)->clearVersionCache();

        try {
            Seismo::info('Checking version fallback');
        } finally {
            @unlink($versionFile);
        }

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('app_version', $body['environment']);
    }

    public function test_dev_build_version_file_sends_full_app_version(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $versionFile = sys_get_temp_dir().'/seismo-dev-version-'.uniqid();
        file_put_contents($versionFile, "1.11.15+dev.95\n");
        config()->set('seismo.version_file', $versionFile);
        $this->app->make(EnvironmentCollector::class)->clearVersionCache();

        try {
            Seismo::info('Checking dev build version');
        } finally {
            @unlink($versionFile);
        }

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('1.11.15+dev.95', $body['environment']['app_version']);
    }

    public function test_missing_client_headers_omits_client_by_default(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        Route::get('/admin/dashboard', function () {
            Seismo::report(new RuntimeException('Admin error'));

            return response()->json(['ok' => true]);
        });

        $this->get('/admin/dashboard')->assertOk();

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('HTTP', $body['source']);
        $this->assertArrayNotHasKey('client', $body['request']);
    }
}
