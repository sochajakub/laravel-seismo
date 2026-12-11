<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = config('seismo.outbox.connection');
        $table = (string) config('seismo.telemetry.table', 'seismo_telemetry');

        Schema::connection($connection)->create($table, function (Blueprint $table): void {
            $table->id();
            $table->string('buffer_key', 191);
            $table->longText('payload');
            $table->index(['buffer_key', 'id']);
        });
    }

    public function down(): void
    {
        $connection = config('seismo.outbox.connection');
        $table = (string) config('seismo.telemetry.table', 'seismo_telemetry');

        Schema::connection($connection)->dropIfExists($table);
    }
};
