<?php

namespace App\Http\Controllers;

use App\Services\DocumentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentPortalController extends Controller
{
    public function __construct(private readonly DocumentStore $documents) {}

    public function profile(Request $request): JsonResponse
    {
        $profile = $this->studentProfile($request);

        return response()->json(['profile' => $profile]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $profile = $this->studentProfile($request);
        $classIds = $this->classIds($profile);
        $activeClassIds = [];

        foreach ($classIds as $classId) {
            $class = $this->documents->get("classes/{$classId}");
            if (! $class || in_array(strtolower((string) ($class['status'] ?? '')), ['inactive', 'archived'], true)) {
                continue;
            }

            $programId = (string) ($class['program'] ?? '');
            $program = $programId !== '' ? $this->documents->get("programs/{$programId}") : null;
            if ($program && ($program['active'] ?? true) === false) {
                continue;
            }

            $activeClassIds[] = $classId;
        }

        $exams = $this->documents->query(
            'exams',
            fn (array $exam): bool => $this->isAssigned($profile, $exam)
                && ((string) ($exam['classId'] ?? '') === ''
                    || in_array((string) $exam['classId'], $activeClassIds, true))
                && strtolower((string) ($exam['approvalStatus'] ?? '')) === 'approved',
        )->map(fn (array $exam, string $examId): array => [
            'id' => $examId,
            'data' => $exam,
        ])->values();

        $results = [];
        $completedCount = 0;
        $attempts = DB::table('firestore_documents')
            ->where('collection_name', 'students')
            ->where('document_id', $this->uid($request))
            ->where('parent_path', 'like', 'examResults/%')
            ->get(['parent_path', 'data']);

        foreach ($attempts as $attemptDocument) {
            $pathParts = explode('/', (string) $attemptDocument->parent_path);
            if (count($pathParts) !== 2 || $pathParts[0] !== 'examResults') {
                continue;
            }

            $examId = $pathParts[1];
            $attempt = (array) json_decode($attemptDocument->data, true, flags: JSON_THROW_ON_ERROR);
            $exam = $this->documents->get("exams/{$examId}") ?? [];
            $status = strtolower((string) ($attempt['status'] ?? 'incomplete'));
            if ($status === 'completed') {
                $completedCount++;
            }

            $subject = trim((string) ($attempt['subject'] ?? $exam['subject'] ?? ''));
            $results[] = [
                'subject' => $subject !== '' ? $subject : "Exam {$examId}",
                'score' => $attempt['score'] ?? '—',
                'status' => $status,
                'submittedAt' => $attempt['submittedAt'] ?? null,
                'total' => $attempt['total'] ?? '—',
                'examId' => $examId,
            ];
        }

        usort($results, static function (array $first, array $second): int {
            return strcmp(
                (string) ($second['submittedAt'] ?? ''),
                (string) ($first['submittedAt'] ?? ''),
            );
        });

        return response()->json([
            'profile' => $profile,
            'exams' => $exams,
            'results' => $results,
            'completedCount' => $completedCount,
        ]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $profile = $this->studentProfile($request);
        $activeClassIds = $this->activeClassIds($profile);
        $exams = $this->documents->query(
            'exams',
            fn (array $exam): bool => $this->isAssigned($profile, $exam)
                && ((string) ($exam['classId'] ?? '') === ''
                    || in_array((string) $exam['classId'], $activeClassIds, true))
                && strtolower((string) ($exam['approvalStatus'] ?? '')) === 'approved',
        );
        $notificationPath = 'users/'.$this->uid($request).'/notifications';

        foreach ($exams as $examId => $exam) {
            $path = "{$notificationPath}/{$examId}";
            if ($this->documents->get($path)) {
                continue;
            }

            $subject = (string) ($exam['subject'] ?? 'New Exam');
            $this->documents->set($path, [
                'examId' => (string) $examId,
                'read' => false,
                'subject' => $subject,
                'message' => "A new exam for {$subject} has been posted.",
                'createdAt' => $exam['createdAt'] ?? now()->toIso8601String(),
            ]);
        }

        $notifications = $this->documents->children($notificationPath)
            ->map(fn (array $notification, string $id): array => [
                ...$notification,
                'id' => $id,
            ])
            ->sortByDesc(fn (array $notification): string => (string) ($notification['createdAt'] ?? ''))
            ->values();

        return response()->json(['notifications' => $notifications]);
    }

    public function markNotificationRead(Request $request, string $notificationId): JsonResponse
    {
        $notificationId = $this->id($notificationId);
        $path = 'users/'.$this->uid($request).'/notifications/'.$notificationId;
        if (! $this->documents->get($path)) {
            abort(404, 'Notification not found.');
        }

        $this->documents->set($path, [
            'read' => true,
            'readAt' => now()->toIso8601String(),
        ], true);

        return response()->json(['success' => true]);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        $path = 'users/'.$this->uid($request).'/notifications';
        foreach ($this->documents->children($path) as $notificationId => $notification) {
            if (($notification['read'] ?? $notification['viewed'] ?? false) === true) {
                continue;
            }
            $this->documents->set("{$path}/{$notificationId}", [
                'read' => true,
                'readAt' => now()->toIso8601String(),
            ], true);
        }

        return response()->json(['success' => true]);
    }

    public function classes(Request $request): JsonResponse
    {
        $profile = $this->studentProfile($request);
        $classes = [];

        foreach ($this->classIds($profile) as $classId) {
            $class = $this->documents->get("classes/{$classId}");
            if (! $class || in_array(strtolower((string) ($class['status'] ?? '')), ['inactive', 'archived'], true)) {
                continue;
            }

            $programId = (string) ($class['program'] ?? '');
            $program = $programId !== '' ? $this->documents->get("programs/{$programId}") : null;
            if ($program && ($program['active'] ?? true) === false) {
                continue;
            }

            $classes[] = [
                ...$class,
                'id' => $classId,
                'programName' => (string) ($program['name'] ?? $programId),
            ];
        }

        return response()->json(['classes' => $classes]);
    }

    public function classDetails(Request $request, string $classId): JsonResponse
    {
        $profile = $this->studentProfile($request);
        $classId = $this->id($classId);
        if (! in_array($classId, $this->classIds($profile), true)) {
            abort(403, 'This class is not assigned to your account.');
        }

        $class = $this->documents->get("classes/{$classId}");
        if (! $class || in_array(strtolower((string) ($class['status'] ?? '')), ['inactive', 'archived'], true)) {
            abort(404, 'Class not found.');
        }

        $programId = (string) ($class['program'] ?? '');
        $program = $programId !== '' ? $this->documents->get("programs/{$programId}") : null;
        $uid = $this->uid($request);
        $exams = $this->documents->query(
            'exams',
            fn (array $exam): bool => (string) ($exam['classId'] ?? '') === $classId
                && strtolower((string) ($exam['approvalStatus'] ?? '')) === 'approved',
        )->map(function (array $exam, string $examId) use ($uid): array {
            $attempt = $this->documents->get("examResults/{$examId}/students/{$uid}");

            return [
                'id' => $examId,
                'data' => $exam,
                'attemptStatus' => $attempt['status'] ?? null,
            ];
        })->values();

        return response()->json([
            'class' => [
                ...$class,
                'id' => $classId,
                'programName' => (string) ($program['name'] ?? $programId),
            ],
            'exams' => $exams,
        ]);
    }

    public function examDetails(Request $request, string $examId): JsonResponse
    {
        $profile = $this->studentProfile($request);
        $examId = $this->id($examId);
        $exam = $this->documents->get("exams/{$examId}");
        $uid = $this->uid($request);
        $attempt = $this->documents->get("examResults/{$examId}/students/{$uid}");
        if (! $exam) {
            if (! $attempt) {
                abort(404, 'Exam not found.');
            }

            return response()->json([
                'exam' => null,
                'attempt' => $attempt,
                'metadata' => array_intersect_key($attempt, array_flip([
                    'teacherId',
                    'classId',
                    'program',
                    'yearBlock',
                    'monitoringEnabled',
                ])),
            ]);
        }
        if (! $this->isAssigned($profile, $exam)) {
            abort(403, 'You are not assigned to this exam.');
        }

        return response()->json([
            'exam' => $exam,
            'attempt' => $attempt,
            'metadata' => $exam,
        ]);
    }

    private function studentProfile(Request $request): array
    {
        $profile = $this->documents->get('users/'.$this->uid($request));
        if (! $profile) {
            abort(404, 'Student profile not found.');
        }
        if (strtolower((string) ($profile['role'] ?? '')) !== 'student') {
            abort(403, 'Student access is required.');
        }

        return $profile;
    }

    private function uid(Request $request): string
    {
        $uid = $request->attributes->get('authUid');
        if (! is_string($uid) || $uid === '') {
            abort(401, 'Login required.');
        }

        return $uid;
    }

    private function classIds(array $profile): array
    {
        $ids = array_map('strval', is_array($profile['classIds'] ?? null) ? $profile['classIds'] : []);
        $primary = (string) ($profile['classId'] ?? '');
        if ($primary !== '') {
            $ids[] = $primary;
        }

        return array_values(array_unique(array_filter($ids, fn (string $id): bool => $id !== '')));
    }

    private function activeClassIds(array $profile): array
    {
        $activeClassIds = [];
        foreach ($this->classIds($profile) as $classId) {
            $class = $this->documents->get("classes/{$classId}");
            if (! $class || in_array(strtolower((string) ($class['status'] ?? '')), ['inactive', 'archived'], true)) {
                continue;
            }

            $programId = (string) ($class['program'] ?? '');
            $program = $programId !== '' ? $this->documents->get("programs/{$programId}") : null;
            if ($program && ($program['active'] ?? true) === false) {
                continue;
            }

            $activeClassIds[] = $classId;
        }

        return $activeClassIds;
    }

    private function isAssigned(array $profile, array $exam): bool
    {
        $classId = (string) ($exam['classId'] ?? '');
        if ($classId !== '') {
            return in_array($classId, $this->classIds($profile), true);
        }

        $program = (string) ($exam['program'] ?? '');
        $yearBlock = (string) ($exam['yearBlock'] ?? '');
        if ($program === '' || $yearBlock === '') {
            return false;
        }

        foreach (is_array($profile['programYearBlocks'] ?? null) ? $profile['programYearBlocks'] : [] as $pair) {
            if (is_array($pair)
                && (string) ($pair['programCode'] ?? '') === $program
                && (string) ($pair['yearBlock'] ?? '') === $yearBlock) {
                return true;
            }
        }

        $programCodes = array_map('strval', is_array($profile['programCodes'] ?? null) ? $profile['programCodes'] : []);
        $yearBlocks = array_map('strval', is_array($profile['yearBlocks'] ?? null) ? $profile['yearBlocks'] : []);
        $hasProgram = in_array($program, $programCodes, true) || (string) ($profile['programCode'] ?? '') === $program;
        $hasYear = in_array($yearBlock, $yearBlocks, true) || (string) ($profile['yearBlock'] ?? '') === $yearBlock;

        return $hasProgram && $hasYear;
    }

    private function id(string $value): string
    {
        if ($value === '' || strlen($value) > 200 || str_contains($value, '/')) {
            abort(404, 'Record not found.');
        }

        return $value;
    }
}
