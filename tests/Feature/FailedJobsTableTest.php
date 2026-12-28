<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class AlwaysFailingTestJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        throw new RuntimeException('Fallo ficticio de prueba');
    }
}

function failedJobsMigration(): object
{
    return require database_path('migrations/2027_02_23_000001_create_failed_jobs_table.php');
}

beforeEach(function (): void {
    // The tracked modules/application still creates these tables; the published package does not.
    Schema::dropIfExists('failed_jobs');
    if (! Schema::hasTable('jobs')) {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }
});

it('records a job that used up its attempts and lets it be retried', function (): void {
    failedJobsMigration()->up();

    Queue::connection('database')->push(new AlwaysFailingTestJob());
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);

    $failed = DB::table('failed_jobs')->sole();
    expect($failed->uuid)->not->toBeEmpty()
        ->and($failed->connection)->toBe('database')
        ->and($failed->exception)->toContain('Fallo ficticio de prueba')
        ->and(DB::table('jobs')->count())->toBe(0);

    Artisan::call('queue:retry', ['id' => [$failed->uuid]]);

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('leaves an existing failed_jobs table and its rows alone', function (): void {
    failedJobsMigration()->up();
    DB::table('failed_jobs')->insert(['uuid' => 'uuid-ficticio', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x']);

    failedJobsMigration()->up();
    failedJobsMigration()->down();

    expect(DB::table('failed_jobs')->where('uuid', 'uuid-ficticio')->exists())->toBeTrue();
});
