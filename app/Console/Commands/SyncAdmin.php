<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class SyncAdmin extends Command
{
    protected $signature = 'admin:sync';

    protected $description = 'Aligne le compte administrateur sur ADMIN_EMAIL et ADMIN_PASSWORD du fichier .env';

    public function handle(): int
    {
        $email = config('admin.email');
        $password = config('admin.password');

        if (! $email || ! $password) {
            $this->error('ADMIN_EMAIL ou ADMIN_PASSWORD manque dans le fichier .env.');
            return self::FAILURE;
        }

        $admin = User::where('role', 'admin')->where('email', $email)->first()
            ?? User::where('role', 'admin')->orderBy('id')->first();

        $other = User::where('email', $email)
            ->when($admin, fn ($q) => $q->where('id', '!=', $admin->id))
            ->exists();

        if ($other) {
            $this->error("L'e-mail $email appartient déjà à un autre compte. Rien n'a été modifié.");
            return self::FAILURE;
        }

        if ($admin) {
            $admin->forceFill([
                'email' => $email,
                'password' => Hash::make($password),
                'status' => 'active',
            ])->save();
            $this->info("Compte administrateur mis à jour : $email");
        } else {
            User::create([
                'name' => 'Administrateur',
                'email' => $email,
                'password' => Hash::make($password),
                'role' => 'admin',
                'status' => 'active',
            ]);
            $this->info("Compte administrateur créé : $email");
        }

        return self::SUCCESS;
    }
}
