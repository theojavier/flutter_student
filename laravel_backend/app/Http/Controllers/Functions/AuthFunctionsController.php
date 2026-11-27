<?php

namespace App\Http\Controllers\Functions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AuthFunctionsController extends FunctionController
{
    public function invoke(Request $request, string $name, array $data): JsonResponse
    {
        return match ($name) {
            'loginWithStudentId' => $this->login($request, $data, 'student'),
            'loginWithTeacherId' => $this->login($request, $data, 'teacher'),
            'loginWithAdminId' => $this->login($request, $data, 'admin'),
            'createUserWithRole' => $this->createUser($request, $data),
            'deleteUser' => $this->deleteUser($request, $data),
            'adminChangeUserPassword' => $this->changePassword($request, $data),
            'changeOwnPassword' => $this->changeOwnPassword($request, $data),
            'resetPasswordById' => $this->checkPasswordResetIdentity($request, $data, false),
            'resetAdminPasswordById' => $this->checkPasswordResetIdentity($request, $data, true),
            'getTeacherClassStudents' => $this->teacherClassStudents($request),
            'getExamCustomToken' => $this->examBearerToken($request, $data),
            'deleteImage' => $this->deleteImage($request, $data),
            'renameProfileImage' => $this->renameProfileImage($request, $data),
            default => response()->json(['error' => "Unsupported function: {$name}"], 501),
        };
    }

    private function login(Request $request, array $data, string $role): JsonResponse
    {
        $idKey = match ($role) {
            'student' => 'studentId',
            default => 'ID',
        };
        $requestKey = match ($role) {
            'student' => 'studentId',
            'teacher' => 'teacherId',
            default => 'adminId',
        };
        $identifier = trim((string) ($data[$requestKey] ?? ''));
        $password = $data['password'] ?? null;
        if ($identifier === '' || ! is_string($password) || $password === '') {
            return response()->json(['error' => ucfirst($role).' ID and password are required.'], 422);
        }
        $attemptKey = strtolower($role.':'.$identifier).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($attemptKey, 5)) {
            return response()->json([
                'error' => 'Too many failed sign-in attempts. Try again in 15 minutes.',
                'attemptsRemaining' => 0,
                'retryAfterSeconds' => RateLimiter::availableIn($attemptKey),
            ], 429);
        }

        $profiles = $this->documents->children('users');
        $profile = $profiles->first(function (array $candidate) use ($idKey, $identifier, $role): bool {
            return strtolower((string) ($candidate['role'] ?? '')) === $role
                && trim((string) ($candidate[$idKey] ?? '')) === $identifier;
        });
        if (! $profile) {
            RateLimiter::hit($attemptKey, 900);

            return response()->json(['error' => 'Invalid ID or password.'], 401);
        }

        $uid = (string) ($profile['UID'] ?? '');
        if ($uid === '') {
            $uid = (string) $profiles->search($profile);
        }
        $account = DB::table('firebase_accounts')->where('uid', $uid)->first();
        if (! $account || ! $account->is_active || ! Hash::check($password, $account->password)) {
            RateLimiter::hit($attemptKey, 900);

            return response()->json(['error' => 'Invalid ID or password.'], 401);
        }

        RateLimiter::clear($attemptKey);
        DB::table('firebase_accounts')->where('uid', $uid)->update(['last_login_at' => now()]);

        return response()->json([
            'accessToken' => $this->issueToken($uid),
            'uid' => $uid,
            'email' => $account->email,
            'role' => $account->role,
            'name' => $account->name,
            'mustChangePassword' => (bool) $account->must_change_password,
            'profileImage' => url('/api/media/profile-images/'.rawurlencode($uid)),
            'program' => $profile['programCode'] ?? $profile['program'] ?? null,
            'programAcronym' => $profile['program'] ?? null,
            'yearBlock' => $profile['yearBlock'] ?? null,
        ]);
    }

    private function createUser(Request $request, array $data): JsonResponse
    {
        $callerUid = $this->uid($request);
        $this->requireRole($callerUid, ['admin']);

        $validated = validator($data, [
            'email' => ['required', 'email', 'max:255', 'unique:firebase_accounts,email'],
            'password' => ['required', 'string', 'min:8'],
            'name' => ['nullable', 'string', 'max:255'],
            'role' => ['required', 'in:student,teacher,admin'],
            'studentId' => ['required_if:role,student', 'nullable', 'string', 'max:255'],
            'ID' => ['required_unless:role,student', 'nullable', 'string', 'max:255'],
            'extraData' => ['nullable', 'array'],
        ])->validate();

        $identifier = $validated['role'] === 'student'
            ? $validated['studentId']
            : $validated['ID'];
        $uid = (string) Str::uuid();
        $profile = array_merge($validated['extraData'] ?? [], [
            'UID' => $uid,
            'email' => $validated['email'],
            'name' => $validated['name'] ?? '',
            'role' => $validated['role'],
            $validated['role'] === 'student' ? 'studentId' : 'ID' => $identifier,
        ]);

        DB::transaction(function () use ($uid, $validated, $identifier, $profile): void {
            DB::table('firebase_accounts')->insert([
                'uid' => $uid,
                'email' => strtolower($validated['email']),
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
                'student_id' => $validated['role'] === 'student' ? $identifier : null,
                'external_id' => $validated['role'] === 'student' ? null : $identifier,
                'name' => $validated['name'] ?? null,
                'profile' => json_encode($profile, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->documents->set("users/{$uid}", $profile);
        });

        return response()->json(['success' => true, 'uid' => $uid], 201);
    }

    private function deleteUser(Request $request, array $data): JsonResponse
    {
        $callerUid = $this->uid($request);
        $this->requireRole($callerUid, ['admin']);
        $uid = trim((string) ($data['uid'] ?? ''));
        if (! preg_match('/^[A-Za-z0-9._-]{1,128}$/', $uid) || in_array($uid, ['.', '..'], true)) {
            return response()->json(['error' => 'Missing UID'], 422);
        }
        if (! $this->documents->get("users/{$uid}")) {
            return response()->json(['error' => 'User document not found'], 404);
        }

        DB::transaction(function () use ($uid): void {
            DB::table('api_tokens')->where('uid', $uid)->delete();
            DB::table('firebase_accounts')->where('uid', $uid)->delete();
            DB::table('firestore_documents')
                ->where('path', 'like', "users/{$uid}/%")
                ->delete();
            $this->documents->delete("users/{$uid}");
        });

        return response()->json([
            'success' => true,
            'message' => "User {$uid} deleted successfully.",
        ]);
    }

    private function changePassword(Request $request, array $data): JsonResponse
    {
        $this->requireRole($this->uid($request), ['admin']);
        $validated = validator($data, [
            'uid' => ['required', 'string', 'max:128'],
            'newPassword' => ['required', 'string', 'min:8'],
        ])->validate();

        $updated = DB::table('firebase_accounts')
            ->where('uid', $validated['uid'])
            ->update([
                'password' => Hash::make($validated['newPassword']),
                'must_change_password' => true,
                'updated_at' => now(),
            ]);
        if (! $updated) {
            return response()->json(['error' => 'Account not found.'], 404);
        }

        DB::table('api_tokens')->where('uid', $validated['uid'])->delete();

        return response()->json(['success' => true]);
    }

    private function changeOwnPassword(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $validated = validator($data, [
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', 'min:8', 'different:currentPassword'],
        ])->validate();

        $account = DB::table('firebase_accounts')->where('uid', $uid)->first();
        if (! $account || ! Hash::check($validated['currentPassword'], $account->password)) {
            return response()->json(['error' => 'Current password is incorrect.'], 422);
        }

        DB::transaction(function () use ($uid, $request, $validated): void {
            DB::table('firebase_accounts')->where('uid', $uid)->update([
                'password' => Hash::make($validated['newPassword']),
                'must_change_password' => false,
                'updated_at' => now(),
            ]);

            DB::table('api_tokens')
                ->where('uid', $uid)
                ->where('id', '!=', $request->attributes->get('authTokenId'))
                ->delete();
        });

        return response()->json(['success' => true, 'mustChangePassword' => false]);
    }

    private function checkPasswordResetIdentity(Request $request, array $data, bool $adminOnly): JsonResponse
    {
        $id = trim((string) ($data['studentId'] ?? $data['id'] ?? $data['adminId'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        if ($id === '' || $email === '') {
            return response()->json(['error' => 'Missing ID or email'], 422);
        }
        $attemptKey = 'password-reset:'.hash('sha256', $email.'|'.$id.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($attemptKey, 5)) {
            return response()->json([
                'error' => 'Too many password reset attempts. Try again in 1 hour.',
                'attemptsRemaining' => 0,
                'retryAfterSeconds' => RateLimiter::availableIn($attemptKey),
            ], 429);
        }
        RateLimiter::hit($attemptKey, 3600);
        $attemptsRemaining = max(0, 5 - RateLimiter::attempts($attemptKey));

        $profile = $this->documents->children('users')->first(function (array $user) use ($id, $email, $adminOnly): bool {
            $idMatches = in_array($id, [
                trim((string) ($user['studentId'] ?? '')),
                trim((string) ($user['ID'] ?? '')),
            ], true);

            return $idMatches
                && strtolower(trim((string) ($user['email'] ?? ''))) === $email
                && (! $adminOnly || strtolower((string) ($user['role'] ?? '')) === 'admin');
        });

        if (! $profile) {
            return response()->json([
                'error' => 'ID and email do not match.',
                'attemptsRemaining' => $attemptsRemaining,
            ], 403);
        }

        return response()->json(['success' => true, 'attemptsRemaining' => $attemptsRemaining]);
    }

    private function examBearerToken(Request $request, array $data): JsonResponse
    {
        $this->uid($request);
        $examId = trim((string) ($data['examId'] ?? ''));
        if ($examId === '' || strlen($examId) > 200 || str_contains($examId, '/')) {
            return response()->json(['error' => 'Missing or invalid examId.'], 422);
        }
        if (! $this->documents->get("exams/{$examId}")) {
            return response()->json(['error' => 'Exam not found.'], 404);
        }

        return response()->json([
            'token' => $request->bearerToken(),
            'authType' => 'bearer',
        ]);
    }

    private function teacherClassStudents(Request $request): JsonResponse
    {
        $uid = $this->uid($request);
        $this->requireRole($uid, ['teacher']);
        $classes = $this->documents->query('classes', fn (array $class): bool => (string) ($class['adviserId'] ?? '') === $uid
            && ! in_array(strtolower((string) ($class['status'] ?? '')), ['archived', 'inactive'], true)
        );
        $users = $this->documents->children('users');
        $exams = $this->documents->children('exams');
        $roster = [];
        $classDetails = [];

        foreach ($classes as $classId => $class) {
            $classIds = array_values(array_unique(array_filter([
                (string) $classId,
                (string) ($class['classId'] ?? ''),
            ])));
            $classInfo = [
                'id' => $classId,
                'classId' => (string) ($class['classId'] ?? $classId),
                'subject' => (string) ($class['subject'] ?? ''),
                'program' => (string) ($class['program'] ?? ''),
                'yearBlock' => (string) ($class['yearBlock'] ?? ''),
                'semester' => (string) ($class['semester'] ?? ''),
                'schoolYear' => (string) ($class['schoolYear'] ?? ''),
            ];
            $active = 0;
            $upcoming = 0;
            foreach ($exams as $exam) {
                if (! in_array((string) ($exam['classId'] ?? ''), $classIds, true)) {
                    continue;
                }
                $status = strtolower((string) ($exam['status'] ?? ''));
                if (in_array($status, ['finished', 'complete', 'completed'], true)) {
                    continue;
                }
                $start = strtotime((string) ($exam['startTime'] ?? ''));
                $end = strtotime((string) ($exam['endTime'] ?? ''));
                if ($start === false || $end === false) {
                    continue;
                }
                if (now()->timestamp >= $start && now()->timestamp < $end) {
                    $active++;
                } elseif (now()->timestamp < $start) {
                    $upcoming++;
                }
            }
            $classInfo['examAccess'] = ['activeExamCount' => $active, 'upcomingExamCount' => $upcoming];
            $classDetails[] = $classInfo;

            foreach ($users as $studentUid => $student) {
                if (strtolower((string) ($student['role'] ?? '')) !== 'student') {
                    continue;
                }
                $assignedIds = array_map('strval', is_array($student['classIds'] ?? null) ? $student['classIds'] : []);
                if (! in_array((string) $classId, $assignedIds, true)
                    && (string) ($student['classId'] ?? '') !== (string) $classId) {
                    continue;
                }
                if (! isset($roster[$studentUid])) {
                    $roster[$studentUid] = [
                        'uid' => $studentUid,
                        'studentId' => (string) ($student['studentId'] ?? ''),
                        'name' => (string) ($student['name'] ?? ''),
                        'email' => (string) ($student['email'] ?? ''),
                        'profileImage' => url('/api/media/profile-images/'.rawurlencode((string) $studentUid)),
                        'program' => (string) ($student['program'] ?? ''),
                        'yearBlock' => (string) ($student['yearBlock'] ?? ''),
                        'semester' => (string) ($student['semester'] ?? ''),
                        'status' => ($student['isActive'] ?? true) === false
                            || in_array(strtolower((string) ($student['status'] ?? '')), ['inactive', 'disabled', 'suspended'], true)
                            ? 'inactive' : 'active',
                        'lastSessionMillis' => $this->timestampMillis(
                            $student['lastLogin'] ?? $student['lastSession'] ?? $student['lastSeenAt'] ?? null,
                        ),
                        'classIds' => [],
                        'classLabels' => [],
                        'examAccessByClass' => [],
                    ];
                }
                $roster[$studentUid]['classIds'][] = (string) $classId;
                $roster[$studentUid]['classLabels'][] = implode(' · ', array_filter([
                    $classInfo['subject'],
                    $classInfo['yearBlock'],
                    $classInfo['semester'],
                ]));
                $roster[$studentUid]['examAccessByClass'][$classId] = $classInfo['examAccess'];
            }
        }

        usort($classDetails, fn (array $a, array $b): int => strcasecmp($a['subject'], $b['subject']));
        foreach ($roster as &$student) {
            $student['classIds'] = array_values(array_unique($student['classIds']));
            $student['classLabels'] = array_values(array_unique($student['classLabels']));
        }
        unset($student);
        usort($roster, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return response()->json(['classes' => $classDetails, 'students' => array_values($roster)]);
    }

    private function deleteImage(Request $request, array $data): JsonResponse
    {
        $this->requireRole($this->uid($request), ['admin']);
        $path = $this->profileImagePath($data['imageUrl'] ?? null, $data['fallbackId'] ?? null);
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return response()->json(['error' => 'Image not found.'], 404);
        }
        Storage::disk('local')->delete($path);

        return response()->json(['success' => true, 'deletedPath' => $path]);
    }

    private function renameProfileImage(Request $request, array $data): JsonResponse
    {
        $this->requireRole($this->uid($request), ['admin']);
        $validated = validator($data, [
            'oldId' => ['required', 'regex:/^[A-Za-z0-9_-]+$/'],
            'newId' => ['required', 'regex:/^[A-Za-z0-9_-]+$/'],
            'type' => ['required', 'in:student,teacher'],
        ])->validate();

        $source = null;
        foreach (['jpg', 'jpeg', 'png'] as $extension) {
            $candidate = "profileImages/{$validated['oldId']}.{$extension}";
            if (Storage::disk('local')->exists($candidate)) {
                $source = $candidate;
                break;
            }
        }
        if (! $source) {
            return response()->json(['error' => 'Image not found.'], 404);
        }
        $destination = 'profileImages/'.$validated['newId'].'.'.pathinfo($source, PATHINFO_EXTENSION);
        if (! Storage::disk('local')->move($source, $destination)) {
            abort(500, 'The profile image could not be renamed.');
        }

        $targetUid = $this->documents->children('users')->search(
            fn (array $profile): bool => strtolower((string) ($profile['role'] ?? '')) === $validated['type']
                && in_array((string) ($profile[$validated['type'] === 'student' ? 'studentId' : 'ID'] ?? ''), [
                    $validated['oldId'],
                    $validated['newId'],
                ], true),
        );

        if (! is_string($targetUid) || $targetUid === '') {
            abort(404, 'User profile for the renamed image was not found.');
        }

        return response()->json([
            'success' => true,
            'newUrl' => url('/api/media/profile-images/'.rawurlencode($targetUid)),
        ]);
    }

    private function profileImagePath(mixed $url, mixed $fallbackId): ?string
    {
        if (is_string($url) && $url !== '') {
            $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
            if (preg_match('~(?:^|/)profileImages/([A-Za-z0-9_-]+\.(?:jpg|jpeg|png))$~i', $path, $matches)) {
                return 'profileImages/'.$matches[1];
            }
        }
        if (is_string($fallbackId) && preg_match('/^[A-Za-z0-9_-]+$/', $fallbackId)) {
            foreach (['jpg', 'jpeg', 'png'] as $extension) {
                $candidate = "profileImages/{$fallbackId}.{$extension}";
                if (Storage::disk('local')->exists($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private function timestampMillis(mixed $value): ?int
    {
        if (is_numeric($value)) {
            $timestamp = (float) $value;

            return (int) ($timestamp > 100_000_000_000 ? $timestamp : $timestamp * 1000);
        }
        if (is_string($value)) {
            $timestamp = strtotime($value);

            return $timestamp === false ? null : $timestamp * 1000;
        }

        return null;
    }

    private function issueToken(string $uid): string
    {
        $plainTextToken = Str::random(80);
        DB::table('api_tokens')->insert([
            'id' => (string) Str::uuid(),
            'uid' => $uid,
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => now()->addDays(30),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $plainTextToken;
    }
}
