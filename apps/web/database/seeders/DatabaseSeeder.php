<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->ensureLocalDatabase();

        $this->call([
            UserSeeder::class,
            LocalOperationsSeeder::class,
        ]);
    }

    private function ensureLocalDatabase(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new \RuntimeException('La carga inicial solo está habilitada en entornos local o de pruebas.');
        }

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            throw new \RuntimeException('La carga inicial requiere SQLite local; no se modificó ninguna base.');
        }

        $database = $connection->getDatabaseName();
        if (app()->environment('testing') && $database === ':memory:') {
            return;
        }

        $expectedPath = realpath(database_path('database.sqlite'));
        $databasePath = realpath($database);
        if ($expectedPath === false || $databasePath !== $expectedPath) {
            throw new \RuntimeException('La carga inicial solo admite apps/web/database/database.sqlite.');
        }
    }
}
