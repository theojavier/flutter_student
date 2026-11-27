<?php

namespace App\Console\Commands;

use App\Services\DocumentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

class ImportFirebaseAuthUsers extends Command
{
    protected $signature = 'auth:import-firebase-users
        {file : JSON metadata produced by migration_tools/export-auth-users.mjs}
        {passwordFile : New CSV file for securely distributing temporary passwords}';

    protected $description = 'Create Laravel accounts for matching Firebase Auth users with temporary passwords.';

    public function handle(DocumentStore $documents): int
    {
        $file = $this->argument('file');
        if (! is_file($file) || ! is_readable($file)) {
            $this->error('The Firebase Auth export does not exist or cannot be read.');

            return self::FAILURE;
        }

        try {
            $users = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->error('The Firebase Auth export is not valid JSON: '.$exception->getMessage());

            return self::FAILURE;
        }
        if (! is_array($users) || ! array_is_list($users)) {
            $this->error('Expected a JSON array from the Firebase Auth metadata exporter.');

            return self::FAILURE;
        }

        $toCreate = [];
        $passwordRows = [];
        $skipped = [
            'disabled' => 0,
            'invalid' => 0,
            'missing_profile' => 0,
            'existing_uid' => 0,
            'email_conflict' => 0,
        ];
        $seenUids = [];
        $seenEmails = [];

        foreach ($users as $user) {
            if (! is_array($user)) {
                $skipped['invalid']++;

                continue;
            }

            $uid = trim((string) ($user['uid'] ?? ''));
            $email = strtolower(trim((string) ($user['email'] ?? '')));
            if ($uid === '' || strlen($uid) > 128 || str_contains($uid, '/')
                || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped['invalid']++;

                continue;
            }
            if (($user['disabled'] ?? false) === true) {
                $skipped['disabled']++;

                continue;
            }
            if (isset($seenUids[$uid]) || isset($seenEmails[$email])) {
                $skipped['invalid']++;

                continue;
            }
            $seenUids[$uid] = true;
            $seenEmails[$email] = true;

            $profile = $documents->get("users/{$uid}");
            if (! $profile) {
                $skipped['missing_profile']++;

                continue;
            }

            $customClaims = is_array($user['customClaims'] ?? null) ? $user['customClaims'] : [];
            $role = strtolower(trim((string) ($profile['role'] ?? $customClaims['role'] ?? '')));
            if (! in_array($role, ['student', 'teacher', 'admin'], true)) {
                $skipped['invalid']++;

                continue;
            }

            $loginId = $role === 'student'
                ? trim((string) ($profile['studentId'] ?? ''))
                : trim((string) ($profile['ID'] ?? $profile[$role.'Id'] ?? ''));
            if ($loginId === '') {
                $skipped['invalid']++;

                continue;
            }

            if (DB::table('firebase_accounts')->where('uid', $uid)->exists()) {
                $skipped['existing_uid']++;

                continue;
            }
            if (DB::table('firebase_accounts')->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                $skipped['email_conflict']++;

                continue;
            }

            $profile['UID'] = $uid;
            $profile['email'] = $email;
            $profile['role'] = $role;
            if ($role === 'student') {
                $profile['studentId'] = $loginId;
            } else {
                $profile['ID'] = $loginId;
            }

            $temporaryPassword = Str::random(32);
            $toCreate[] = [
                'uid' => $uid,
                'email' => $email,
                'password' => Hash::make($temporaryPassword),
                'role' => $role,
                'student_id' => $role === 'student' ? $loginId : null,
                'external_id' => $role === 'student' ? null : $loginId,
                'name' => trim((string) ($profile['name'] ?? $user['displayName'] ?? '')),
                'profile' => json_encode($profile, JSON_THROW_ON_ERROR),
                'is_active' => true,
                'must_change_password' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $passwordRows[] = [$uid, $email, $role, $loginId, $temporaryPassword];
        }

        if ($toCreate === []) {
            $this->info('No eligible Firebase Auth users need importing.');
            $this->printSkippedCounts($skipped);

            return self::SUCCESS;
        }

        $passwordFile = $this->passwordFilePath($this->argument('passwordFile'));
        if (! $passwordFile) {
            return self::FAILURE;
        }

        $passwordFileCreated = false;
        $importCompleted = false;
        try {
            $handle = fopen($passwordFile, 'x');
            if ($handle === false) {
                $this->error('Could not create the temporary-password file; choose a new path.');

                return self::FAILURE;
            }
            $passwordFileCreated = true;

            try {
                if (fputcsv($handle, ['uid', 'email', 'role', 'login_id', 'temporary_password']) === false) {
                    throw new RuntimeException('Could not write the temporary-password CSV header.');
                }
                foreach ($passwordRows as $row) {
                    if (fputcsv($handle, $row) === false) {
                        throw new RuntimeException('Could not write a temporary-password CSV row.');
                    }
                }
            } finally {
                fclose($handle);
            }

            DB::transaction(function () use ($toCreate, $documents): void {
                foreach ($toCreate as $account) {
                    DB::table('firebase_accounts')->insert($account);
                    $profile = json_decode($account['profile'], true, flags: JSON_THROW_ON_ERROR);
                    $documents->set("users/{$account['uid']}", $profile, true);
                }
            });
            $importCompleted = true;
        } finally {
            if ($passwordFileCreated && ! $importCompleted && is_file($passwordFile) && ! unlink($passwordFile)) {
                throw new RuntimeException('Import failed and the temporary-password file could not be removed.');
            }
        }

        $this->info('Imported '.count($toCreate).' Firebase Auth accounts with unique temporary passwords.');
        $this->line("Temporary passwords were written to: {$passwordFile}");
        $this->warn('Keep that CSV private, distribute each password securely, then delete the file.');
        $this->warn('Imported accounts must change their temporary password before using other API endpoints.');
        $this->printSkippedCounts($skipped);

        return self::SUCCESS;
    }

    private function passwordFilePath(string $file): ?string
    {
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'csv') {
            $this->error('The temporary-password output must be a CSV file.');

            return null;
        }

        $directory = dirname($file);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            $this->error('Could not create the temporary-password output directory.');

            return null;
        }

        $realDirectory = realpath($directory);
        $basePath = realpath(base_path());
        if ($realDirectory === false || $basePath === false) {
            $this->error('Could not resolve the temporary-password output path.');

            return null;
        }

        $resolvedFile = $realDirectory.DIRECTORY_SEPARATOR.basename($file);
        $basePrefix = rtrim(strtolower($basePath), '\\/').DIRECTORY_SEPARATOR;
        if (str_starts_with(strtolower($resolvedFile), $basePrefix)) {
            $this->error('Save the temporary-password CSV outside the Laravel project.');

            return null;
        }
        if (file_exists($resolvedFile)) {
            $this->error('The temporary-password output already exists; choose a new file name.');

            return null;
        }

        return $resolvedFile;
    }

    private function printSkippedCounts(array $skipped): void
    {
        $summary = [];
        foreach ($skipped as $reason => $count) {
            if ($count > 0) {
                $summary[] = "{$reason}: {$count}";
            }
        }
        if ($summary !== []) {
            $this->warn('Skipped accounts — '.implode(', ', $summary).'.');
        }
    }
}
