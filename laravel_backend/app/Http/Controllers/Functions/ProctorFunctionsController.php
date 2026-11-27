<?php

namespace App\Http\Controllers\Functions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProctorFunctionsController extends FunctionController
{
    private const EVENT_TYPES = [
        'face_lost' => ['weight' => 2, 'minGapMs' => 4000],
        'camera_stalled' => ['weight' => 3, 'minGapMs' => 4000],
        'camera_lost' => ['weight' => 4, 'minGapMs' => 4000],
        'multiple_faces' => ['weight' => 3, 'minGapMs' => 4000],
        'eyes_closed_long' => ['weight' => 1, 'minGapMs' => 4000],
        'looking_away' => ['weight' => 1, 'minGapMs' => 4000],
        'camera_bad_heartbeat' => ['weight' => 2, 'minGapMs' => 0, 'serverOnly' => true],
        'camera_telemetry_missing' => ['weight' => 3, 'minGapMs' => 0, 'serverOnly' => true],
    ];

    public function invoke(Request $request, string $name, array $data): JsonResponse
    {
        return match ($name) {
            'recordExamHeartbeat' => $this->heartbeat($request, $data),
            'getExamStrikeCount' => $this->strikeCount($request, $data),
            'registerExamStrike' => $this->registerStrike($request, $data),
            'getExamOnlineStatus' => $this->onlineStatus($request, $data),
            'startExamMonitoring' => $this->monitoring($request, $data, true),
            'stopExamMonitoring' => $this->monitoring($request, $data, false),
            'markExamIncomplete' => $this->markIncomplete($request, $data),
            'markIncomplete' => $this->markIncomplete($request, $data),
            'reportProctorEvent' => $this->reportEvent($request, $data),
            'updateCheatStats' => $this->updateCheatStats($request, $data),
            'updateExamStatusesMonthly' => $this->updateExamStatuses($request),
            'cleanupInactiveStudents' => $this->cleanupInactiveStudents($request),
            default => response()->json(['error' => "Unsupported function: {$name}"], 501),
        };
    }

    private function heartbeat(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        if (isset($data['studentId']) && $data['studentId'] !== $uid) {
            abort(403, 'You can only update your own heartbeat.');
        }
        $exam = $this->document("exams/{$examId}");
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $previous = $this->documents->get($studentPath) ?? [];
        if (in_array($previous['status'] ?? null, ['completed', 'incomplete'], true)) {
            return response()->json([
                'success' => true,
                'ignored' => true,
                'status' => $previous['status'],
                'examId' => $examId,
                'studentId' => $uid,
            ]);
        }

        $camera = $data['camera'] ?? null;
        $fields = ['cameraTelemetryAt' => now()->toIso8601String()];
        $event = null;
        if (! is_array($camera)) {
            $missing = (int) ($previous['cameraMissingBeats'] ?? 0) + 1;
            $fields['cameraMissingBeats'] = $missing;
            $fields['cameraStatus'] = 'unknown';
            if ($missing >= 3 && $missing % 3 === 0) {
                $event = ['type' => 'camera_telemetry_missing', 'durationMs' => $missing * 60_000];
            }
        } else {
            $fields['cameraMissingBeats'] = 0;
            $cameraStatus = substr((string) ($camera['status'] ?? 'unknown'), 0, 20);
            $age = is_numeric($camera['frameAgeMs'] ?? null) ? (float) $camera['frameAgeMs'] : -1;
            $healthy = $cameraStatus === 'ok' && $age >= 0 && $age < 10_000;
            $fields['cameraStatus'] = $healthy ? 'ok' : ($cameraStatus === 'ok' ? 'stalled' : $cameraStatus);
            if ($healthy) {
                $fields['cameraBadBeats'] = 0;
                $fields['lastCameraOkAt'] = now()->toIso8601String();
            } elseif (($camera['phase'] ?? null) === 'exam') {
                $bad = (int) ($previous['cameraBadBeats'] ?? 0) + 1;
                $fields['cameraBadBeats'] = $bad;
                if ($bad >= 2) {
                    $event = ['type' => 'camera_bad_heartbeat', 'durationMs' => $bad * 60_000];
                }
            }
        }

        $now = now()->toIso8601String();
        $this->documents->set($studentPath, [
            'examId' => $examId,
            'uid' => $uid,
            'studentId' => $uid,
            'status' => 'in-progress',
            'isActive' => true,
            'lastHeartbeatAt' => $now,
            'lastSeenAt' => $now,
            'updatedAt' => $now,
            'subject' => $exam['subject'] ?? null,
            'teacher' => $exam['creator'] ?? $exam['teacher'] ?? $exam['createdBy'] ?? null,
            'startTime' => $exam['startTime'] ?? null,
            'endTime' => $exam['endTime'] ?? null,
            'monitoringEnabled' => ($exam['monitoringEnabled'] ?? false) === true,
            'createdAt' => $previous['createdAt'] ?? $now,
            ...$fields,
        ], true);
        if ($event) {
            $this->recordEvent($examId, $uid, $event + ['source' => 'heartbeat']);
        }

        return response()->json([
            'success' => true,
            'examId' => $examId,
            'studentId' => $uid,
            'heartbeatIntervalSeconds' => 60,
            'timestamp' => (int) floor(microtime(true) * 1000),
        ]);
    }

    private function strikeCount(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $exam = $this->document("exams/{$examId}");
        $user = $this->user($uid);
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $student = $this->document($studentPath);
        $statePath = "{$studentPath}/strikeState/current";
        $state = $this->documents->get($statePath);
        $this->assertAssignedStudent($user, $exam);
        $legacy = $this->strikeValue($student['cheatingCount'] ?? 0, 'cheatingCount');
        $count = $state ? $this->strikeValue($state['count'] ?? 0, 'strikeState count') : $legacy;
        if (! $state) {
            $this->documents->set($statePath, [
                'count' => $count,
                'initializedAt' => now()->toIso8601String(),
                'updatedAt' => now()->toIso8601String(),
            ]);
        }
        if ($legacy !== $count) {
            $this->documents->set($studentPath, ['cheatingCount' => $count], true);
        }

        return response()->json([
            'success' => true,
            'cheatingCount' => $count,
            'strikeLimit' => $this->strikeLimit($exam),
        ]);
    }

    private function registerStrike(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $eventId = (string) ($data['eventId'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_-]{8,128}$/', $eventId)) {
            return response()->json(['error' => 'Invalid eventId.'], 422);
        }
        $examPath = "exams/{$examId}";
        $exam = $this->document($examPath);
        $user = $this->user($uid);
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $statePath = "{$studentPath}/strikeState/current";
        $eventPath = "{$studentPath}/strikeEvents/{$eventId}";

        return DB::transaction(function () use ($eventId, $exam, $user, $studentPath, $statePath, $eventPath): JsonResponse {
            DB::table('firestore_documents')->where('path', $studentPath)->lockForUpdate()->first();
            $student = $this->document($studentPath);
            $state = $this->documents->get($statePath);
            $limit = $this->strikeLimit($exam);
            $this->assertAssignedStudent($user, $exam);
            $count = $state
                ? $this->strikeValue($state['count'] ?? 0, 'strikeState count')
                : $this->strikeValue($student['cheatingCount'] ?? 0, 'cheatingCount');

            if ($this->documents->get($eventPath)) {
                return response()->json([
                    'success' => true,
                    'duplicate' => true,
                    'cheatingCount' => $count,
                    'strikeLimit' => $limit,
                ]);
            }
            if (($student['status'] ?? null) !== 'in-progress') {
                abort(412, 'Strikes can only be registered during an active exam.');
            }
            if (in_array(strtolower((string) ($exam['status'] ?? '')), ['finished', 'completed', 'complete', 'cancelled', 'canceled'], true)
                || now()->timestamp < $this->timestamp($exam['startTime'] ?? null)
                || now()->timestamp > $this->timestamp($exam['endTime'] ?? null)) {
                abort(412, 'This exam is not currently active.');
            }
            $nowMs = (int) floor(microtime(true) * 1000);
            $lastStrike = (int) ($state['lastStrikeAtMs'] ?? 0);
            if ($lastStrike > 0 && $nowMs - $lastStrike < 800) {
                abort(429, 'Strike registration is rate limited.');
            }
            $next = $count + 1;
            $this->documents->set($statePath, [
                'count' => $next,
                'lastStrikeAtMs' => $nowMs,
                'updatedAt' => now()->toIso8601String(),
                'initializedAt' => $state['initializedAt'] ?? now()->toIso8601String(),
            ], true);
            $this->documents->set($studentPath, [
                'cheatingCount' => $next,
                'lastCheatingUpdate' => now()->toIso8601String(),
            ], true);
            $this->documents->set($eventPath, [
                'eventId' => $eventId,
                'countAfter' => $next,
                'createdAt' => now()->toIso8601String(),
                'source' => 'exam-proctoring',
            ]);

            return response()->json([
                'success' => true,
                'duplicate' => false,
                'cheatingCount' => $next,
                'strikeLimit' => $limit,
            ]);
        });
    }

    private function onlineStatus(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $this->document("exams/{$examId}");
        $students = $this->documents->children("examResults/{$examId}/students");
        $active = [];
        $stale = [];
        $cutoff = now()->subSeconds(180)->timestamp;
        foreach ($students as $studentId => $student) {
            $heartbeat = $this->timestamp($student['lastHeartbeatAt'] ?? null);
            if (($student['isActive'] ?? false) && $heartbeat > $cutoff) {
                $active[] = $studentId;
            } elseif ($heartbeat <= $cutoff) {
                $stale[] = $studentId;
            }
        }
        $inactiveCount = $students->count() - count($active);

        return response()->json([
            'examId' => $examId,
            'totalStudents' => $students->count(),
            'activeStudents' => count($active),
            'inactiveStudents' => $inactiveCount,
            'staleStudents' => count($stale),
            'activeStudentIds' => $active,
            'staleStudentIds' => $stale,
            'heartbeatTimeoutSeconds' => 180,
        ]);
    }

    private function monitoring(Request $request, array $data, bool $enabled): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $user = $this->requireRole($uid, ['admin', 'teacher']);
        $exam = $this->document("exams/{$examId}");
        $role = strtolower((string) ($user['role'] ?? ''));
        if ($role === 'teacher'
            && ((string) ($exam['teacherId'] ?? '') !== (string) ($user['ID'] ?? '')
                || ($exam['approvalStatus'] ?? null) !== 'approved')) {
            abort(403, 'Only the assigned teacher can manage an approved exam.');
        }
        if ($enabled && $this->examEnded($exam)) {
            abort(412, 'Finished exams cannot be started.');
        }

        $this->documents->set("exams/{$examId}", $enabled ? [
            'monitoringEnabled' => true,
            'status' => 'ongoing',
            'monitoringStartedAt' => now()->toIso8601String(),
            'monitoringStartedBy' => $uid,
            'monitoringStoppedAt' => null,
            'monitoringStoppedReason' => null,
        ] : [
            'monitoringEnabled' => false,
            'status' => $this->examEnded($exam) ? 'finished' : 'upcoming',
            'monitoringStoppedAt' => now()->toIso8601String(),
            'monitoringStoppedBy' => $uid,
            'monitoringStoppedReason' => 'manual',
        ], true);

        return response()->json(['success' => true, 'examId' => $examId, 'monitoringEnabled' => $enabled]);
    }

    private function markIncomplete(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $studentId = (string) ($data['uid'] ?? $uid);
        if ($studentId !== $uid) {
            abort(403, 'You can only update your own exam status.');
        }
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $student = $this->documents->get($studentPath);
        if (! $student) {
            return response()->json(['success' => true, 'updated' => false, 'reason' => 'student-doc-missing']);
        }
        if (in_array($student['status'] ?? null, ['completed', 'incomplete'], true)) {
            return response()->json(['success' => true, 'updated' => false, 'reason' => $student['status']]);
        }
        $this->documents->set($studentPath, [
            'status' => 'incomplete',
            'incompleteReason' => 'manual_mark_incomplete',
            'isActive' => false,
            'currentIndex' => 'stopped',
            'submittedAt' => now()->toIso8601String(),
            'updatedAt' => now()->toIso8601String(),
            'lastHeartbeatAt' => $student['lastHeartbeatAt'] ?? now()->toIso8601String(),
        ], true);

        return response()->json(['success' => true, 'updated' => true, 'reason' => 'manual_mark_incomplete']);
    }

    private function reportEvent(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $eventId = (string) ($data['eventId'] ?? '');
        $type = (string) ($data['type'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $eventId)
            || ! isset(self::EVENT_TYPES[$type])
            || (self::EVENT_TYPES[$type]['serverOnly'] ?? false)) {
            return response()->json(['error' => 'Invalid proctor event.'], 422);
        }
        $result = $this->recordEvent($examId, $uid, [
            'type' => $type,
            'eventId' => $eventId,
            'durationMs' => $data['durationMs'] ?? 0,
            'clientTs' => $data['clientTs'] ?? null,
            'source' => 'client',
        ]);

        return response()->json(['success' => true, 'recorded' => $result]);
    }

    private function updateCheatStats(Request $request, array $data): JsonResponse
    {
        $this->requireRole($this->uid($request), ['admin']);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $students = $this->documents->children("examResults/{$examId}/students");
        $cheated = $students->filter(fn (array $student): bool => (int) ($student['cheatingCount'] ?? 0) > 0)->count();
        $exam = $this->documents->get("exams/{$examId}") ?? [];
        $stats = [
            'subject' => $exam['subject'] ?? 'Unknown',
            'totalStudents' => $students->count(),
            'cheatedStudents' => $cheated,
            'cheatRate' => $students->isEmpty() ? 0 : $cheated / $students->count(),
            'lastUpdated' => now()->toIso8601String(),
        ];
        $this->documents->set("examCheatStats/{$examId}", $stats, true);

        return response()->json(['success' => true, ...$stats]);
    }

    private function updateExamStatuses(Request $request): JsonResponse
    {
        $this->requireRole($this->uid($request), ['admin']);
        $updated = 0;
        foreach ($this->documents->children('exams') as $examId => $exam) {
            $normalized = strtolower((string) ($exam['status'] ?? ''));
            if (in_array($normalized, ['finished', 'finish', 'completed', 'complete'], true)) {
                $status = 'finished';
            } elseif (! isset($exam['startTime'], $exam['endTime'])) {
                $status = 'ongoing';
            } else {
                $end = $this->timestamp($exam['endTime']);
                $status = $end > 0 && now()->timestamp >= $end ? 'finished' : 'ongoing';
            }
            if ($normalized !== $status) {
                $this->documents->set("exams/{$examId}", ['status' => $status], true);
                $updated++;
            }
        }

        return response()->json(['success' => true, 'updatedCount' => $updated]);
    }

    private function cleanupInactiveStudents(Request $request): JsonResponse
    {
        $this->requireRole($this->uid($request), ['admin']);
        $processed = 0;
        $processedExams = 0;
        $autoStopped = 0;
        foreach ($this->documents->children('exams')->filter(
            fn (array $exam): bool => ($exam['monitoringEnabled'] ?? false) === true,
        ) as $examId => $exam) {
            $end = $this->timestamp($exam['endTime'] ?? null);
            $expired = $end > 0 && now()->timestamp >= $end + 300;
            foreach ($this->documents->children("examResults/{$examId}/students") as $uid => $student) {
                $heartbeat = $this->timestamp($student['lastHeartbeatAt'] ?? null);
                $stale = $heartbeat === 0 || $heartbeat <= now()->subSeconds(180)->timestamp;
                if (($student['isActive'] ?? false) !== true
                    || in_array($student['status'] ?? null, ['completed', 'incomplete'], true)
                    || (! $expired && ! $stale)) {
                    continue;
                }
                $this->documents->set("examResults/{$examId}/students/{$uid}", [
                    'status' => 'incomplete',
                    'incompleteReason' => $expired ? 'exam_ended' : 'heartbeat_timeout',
                    'isActive' => false,
                    'currentIndex' => 'stopped',
                    'submittedAt' => now()->toIso8601String(),
                    'updatedAt' => now()->toIso8601String(),
                ], true);
                $processed++;
            }
            if ($expired) {
                $this->documents->set("exams/{$examId}", [
                    'status' => 'finished',
                    'monitoringEnabled' => false,
                    'monitoringStoppedAt' => now()->toIso8601String(),
                    'monitoringStoppedReason' => 'auto_expired',
                ], true);
                $autoStopped++;
            }
            $processedExams++;
        }

        return response()->json([
            'success' => true,
            'processed' => $processed,
            'processedExams' => $processedExams,
            'autoStoppedExams' => $autoStopped,
        ]);
    }

    private function recordEvent(string $examId, string $uid, array $event): bool
    {
        $type = (string) ($event['type'] ?? '');
        $definition = self::EVENT_TYPES[$type] ?? null;
        if (! $definition) {
            return false;
        }
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $eventId = (string) ($event['eventId'] ?? bin2hex(random_bytes(16)));
        $eventPath = "{$studentPath}/proctorEvents/{$eventId}";

        return DB::transaction(function () use ($studentPath, $eventPath, $event, $type, $definition): bool {
            DB::table('firestore_documents')->where('path', $studentPath)->lockForUpdate()->first();
            $student = $this->documents->get($studentPath);
            if (! $student || in_array($student['status'] ?? null, ['completed', 'incomplete'], true)
                || $this->documents->get($eventPath)) {
                return false;
            }
            $count = (int) ($student['proctorEventCount'] ?? 0);
            if ($count >= 500) {
                return false;
            }
            $nowMs = (int) floor(microtime(true) * 1000);
            $last = (int) (($student['proctorLastEventMs'] ?? [])[$type] ?? 0);
            if (($definition['minGapMs'] ?? 0) > 0 && $nowMs - $last < $definition['minGapMs']) {
                return false;
            }
            $duration = min(600_000, max(0, (int) round((float) ($event['durationMs'] ?? 0))));
            $points = $definition['weight'] + min(3, (int) floor($duration / 10_000));
            $score = (int) ($student['proctorScore'] ?? 0) + $points;
            $risk = $score >= 25 ? 'high' : ($score >= 12 ? 'review' : 'low');
            $counts = is_array($student['proctorCounts'] ?? null) ? $student['proctorCounts'] : [];
            $counts[$type] = (int) ($counts[$type] ?? 0) + 1;
            $lastEvents = is_array($student['proctorLastEventMs'] ?? null) ? $student['proctorLastEventMs'] : [];
            $lastEvents[$type] = $nowMs;
            $this->documents->set($eventPath, [
                'type' => $type,
                'source' => $event['source'] ?? 'client',
                'points' => $points,
                'durationMs' => $duration,
                'clientTs' => is_numeric($event['clientTs'] ?? null) ? (float) $event['clientTs'] : null,
                'scoreAfter' => $score,
                'createdAt' => now()->toIso8601String(),
            ]);
            $this->documents->set($studentPath, [
                'proctorScore' => $score,
                'proctorRisk' => $risk,
                'proctorEventCount' => $count + 1,
                'proctorCounts' => $counts,
                'proctorLastEventMs' => $lastEvents,
                'lastProctorEventAt' => now()->toIso8601String(),
                'flagged' => $risk !== 'low',
                ...($risk !== 'low' && empty($student['flagged'])
                    ? ['flaggedAt' => now()->toIso8601String()]
                    : []),
            ], true);

            return true;
        });
    }

    private function assertAssignedStudent(array $user, array $exam): void
    {
        if (strtolower((string) ($user['role'] ?? '')) !== 'student') {
            abort(403, 'Only students can register exam strikes.');
        }
        $examClass = trim((string) ($exam['classId'] ?? ''));
        $classIds = array_map('strval', $user['classIds'] ?? []);
        if ($examClass !== '' && (in_array($examClass, $classIds, true) || (string) ($user['classId'] ?? '') === $examClass)) {
            return;
        }
        if ($examClass !== ''
            || strtolower((string) ($user['program'] ?? $user['programCode'] ?? '')) !== strtolower((string) ($exam['program'] ?? ''))
            || (string) ($user['yearBlock'] ?? '') !== (string) ($exam['yearBlock'] ?? '')) {
            abort(403, 'Student is not assigned to this exam.');
        }
    }

    private function strikeValue(mixed $value, string $field): int
    {
        if (! is_numeric($value) || (int) $value < 0 || (float) $value !== (float) (int) $value) {
            abort(412, "Invalid {$field}; strike count requires review.");
        }

        return (int) $value;
    }

    private function strikeLimit(array $exam): int
    {
        $limit = filter_var($exam['strikeLimit'] ?? null, FILTER_VALIDATE_INT);

        return $limit !== false && $limit >= 1 && $limit <= 50 ? $limit : 50;
    }

    private function timestamp(mixed $value): int
    {
        if (is_numeric($value)) {
            $timestamp = (float) $value;

            return (int) ($timestamp > 100_000_000_000 ? $timestamp / 1000 : $timestamp);
        }
        if (is_string($value)) {
            $parsed = strtotime($value);

            return $parsed === false ? 0 : $parsed;
        }

        return 0;
    }

    private function id(mixed $value, string $name): string
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > 200 || str_contains($value, '/')) {
            abort(422, "Invalid {$name}.");
        }

        return trim($value);
    }

    private function examEnded(array $exam): bool
    {
        return in_array(strtolower((string) ($exam['status'] ?? '')), ['finished', 'complete', 'completed'], true)
            || ($this->timestamp($exam['endTime'] ?? null) > 0
                && $this->timestamp($exam['endTime']) <= now()->timestamp);
    }
}
