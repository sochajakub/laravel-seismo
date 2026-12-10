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
        $table = (string) config('seismo.outbox.table', 'seismo_outbox');

        Schema::connection($connection)->create($table, function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 36)->unique();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        $connection = config('seismo.outbox.connection');
        $table = (string) config('seismo.outbox.table', 'seismo_outbox');

        Schema::connection($connection)->dropIfExists($table);
    }
};
