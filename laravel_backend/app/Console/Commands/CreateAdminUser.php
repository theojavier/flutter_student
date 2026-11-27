<?php

namespace App\Console\Commands;

use App\Services\DocumentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CreateAdminUser extends Command
{
    protected $signature = 'app:create-admin';

    protected $description = 'Create the first Laravel-backed administrator interactively.';

    public function handle(DocumentStore $documents): int
    {
        $email = strtolower(trim((string) $this->ask('Admin email')));
        $id = trim((string) $this->ask('Admin ID'));
        $name = trim((string) $this->ask('Admin name'));
        $password = (string) $this->secret('Admin password (at least 8 characters)');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $id === '' || strlen($id) > 255 || strlen($password) < 8) {
            $this->error('Enter a valid email and ID, and a password of at least 8 characters.');

            return self::FAILURE;
        }
        if (DB::table('firebase_accounts')->where('email', $email)->exists()) {
            $this->error('An account already uses this email.');

            return self::FAILURE;
        }

        $uid = (string) Str::uuid();
        $profile = [
            'UID' => $uid,
            'email' => $email,
            'name' => $name,
            'role' => 'admin',
            'ID' => $id,
        ];
        DB::transaction(function () use ($uid, $email, $name, $id, $password, $profile, $documents): void {
            DB::table('firebase_accounts')->insert([
                'uid' => $uid,
                'email' => $email,
                'password' => Hash::make($password),
                'role' => 'admin',
                'external_id' => $id,
                'name' => $name,
                'profile' => json_encode($profile, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $documents->set("users/{$uid}", $profile);
        });

        $this->info("Created admin account {$uid}.");

        return self::SUCCESS;
    }
}
