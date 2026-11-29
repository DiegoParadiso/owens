<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BootstrapAdminCommand extends Command
{
    protected $signature = 'owens:bootstrap-admin {--confirm-neon : Confirm that you intend to create the administrator in the configured PostgreSQL database}';

    protected $description = 'Create the initial Owens administrator without seeding business data';

    public function handle(): int
    {
        if (!app()->environment('local', 'testing')) {
            $this->error('Este comando solo puede ejecutarse desde un entorno local o de pruebas.');

            return self::FAILURE;
        }

        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql' && !app()->environment('testing') && !$this->option('confirm-neon')) {
            $this->error('La conexión es PostgreSQL. Repite el comando con --confirm-neon solo si verificaste que apunta a la base Neon correcta.');

            return self::FAILURE;
        }

        if (!in_array($driver, ['pgsql', 'sqlite'], true)) {
            $this->error('La conexión configurada no es PostgreSQL ni SQLite. No se realizó ningún cambio.');

            return self::FAILURE;
        }

        $email = 'admin@owens.com';
        if (DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $this->error('Ya existe una cuenta con ese correo. No se modificó ninguna contraseña.');

            return self::FAILURE;
        }

        $password = $this->secret('Nueva contraseña del administrador (mínimo 12 caracteres)');
        if (!is_string($password) || strlen($password) < 12) {
            $this->error('La contraseña debe tener al menos 12 caracteres. No se creó la cuenta.');

            return self::FAILURE;
        }

        $confirmation = $this->secret('Confirma la nueva contraseña');
        if (!is_string($confirmation) || !hash_equals($password, $confirmation)) {
            $this->error('Las contraseñas no coinciden. No se creó la cuenta.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($email, $password): void {
            if (DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw new \RuntimeException('La cuenta de administrador se creó en otra operación; no se modificó.');
            }

            User::create([
                'name' => 'N. Admin',
                'email' => $email,
                'password' => $password,
                'role' => 'admin',
            ]);
        });

        $this->info('Cuenta admin@owens.com creada. La contraseña no se mostró ni se guardó en texto plano.');

        return self::SUCCESS;
    }
}