<?php

namespace App\Http\Controllers\Functions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ExamFunctionsController extends FunctionController
{
    public function invoke(Request $request, string $name, array $data): JsonResponse
    {
        return match ($name) {
            'saveQuestion' => $this->saveQuestion($request, $data),
            'loadExamQuestions' => $this->loadExamQuestions($request, $data),
            'getExamQuestion' => $this->getExamQuestion($request, $data),
            'submitExam' => $this->submitExam($request, $data),
            'submitExamForReview' => $this->submitForReview($request, $data),
            'reviewExam' => $this->reviewExam($request, $data),
            'markReviewNoteRead' => $this->markReviewNoteRead($request, $data),
            'getCheatClipUploadUrl' => $this->clipUploadUrl($request, $data),
            'getExamSnapshotUploadUrl' => $this->snapshotUploadUrl($request, $data),
            default => response()->json(['error' => "Unsupported function: {$name}"], 501),
        };
    }

    public function upload(Request $request, string $path): JsonResponse
    {
        $uid = $this->uid($request);
        $validatedPath = trim(rawurldecode($path), '/');
        if (! $this->isOwnUploadPath($uid, $validatedPath)) {
            return response()->json(['error' => 'Invalid upload path.'], 422);
        }
        $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $file = $request->file('file');
        $maxBytes = str_starts_with($validatedPath, 'exam_snapshots/') ? 1024 * 1024 : 2 * 1024 * 1024;
        if ($file->getSize() > $maxBytes) {
            return response()->json(['error' => 'The uploaded file exceeds the size limit.'], 413);
        }
        $allowedTypes = str_starts_with($validatedPath, 'exam_snapshots/')
            ? ['image/jpeg']
            : ['video/webm', 'video/mp4', 'image/jpeg'];
        if (! in_array($file->getMimeType(), $allowedTypes, true)) {
            return response()->json(['error' => 'Unsupported upload content type.'], 415);
        }
        if (! $file->storeAs(dirname($validatedPath), basename($validatedPath), 'local')) {
            abort(500, 'The upload could not be saved.');
        }

        return response()->json(['success' => true, 'path' => $validatedPath]);
    }

    public function download(Request $request, string $path): Response
    {
        $uid = $this->uid($request);
        $validatedPath = trim(rawurldecode($path), '/');
        if (! $this->isOwnUploadPath($uid, $validatedPath) || ! Storage::disk('local')->exists($validatedPath)) {
            abort(404, 'Upload not found.');
        }

        return Storage::disk('local')->response($validatedPath);
    }

    public function startExam(Request $request, string $examId): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->requireRole($uid, ['student']);
        $examId = $this->id($examId, 'examId');
        $exam = $this->document("exams/{$examId}");
        if (! $this->isAssigned($user, $exam)) {
            abort(403, 'You are not assigned to this exam.');
        }
        if (strtolower((string) ($exam['approvalStatus'] ?? '')) !== 'approved') {
            abort(412, 'This exam has not been approved.');
        }
        if (($exam['monitoringEnabled'] ?? false) !== true) {
            abort(412, 'Monitoring must be enabled before this exam can start.');
        }
        $startTime = $this->timestampMillis($exam['startTime'] ?? null);
        $endTime = $this->timestampMillis($exam['endTime'] ?? null);
        $now = (int) floor(microtime(true) * 1000);
        if ($startTime === null || $endTime === null || $startTime > $endTime
            || $now < $startTime || $now > $endTime) {
            abort(412, 'This exam is outside its scheduled time.');
        }
        $lateEntryMinutes = $exam['lateEntryMinutes'] ?? null;
        if ($lateEntryMinutes !== null && (! is_int($lateEntryMinutes) || $lateEntryMinutes < 5 || $lateEntryMinutes > 60)) {
            abort(412, 'This exam has an invalid late-entry window.');
        }
        $entryDeadline = $lateEntryMinutes === null
            ? $endTime
            : min($endTime, $startTime + ($lateEntryMinutes * 60_000));
        if ($now > $entryDeadline) {
            abort(412, 'The latest time to start this exam has passed.');
        }
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $current = $this->documents->get($studentPath);
        if (in_array($current['status'] ?? null, ['completed', 'incomplete'], true)) {
            abort(412, 'This exam attempt has already ended.');
        }
        if (($current['status'] ?? null) === 'in-progress') {
            return response()->json([
                'success' => true,
                'examId' => $examId,
                'currentIndex' => $current['currentIndex'] ?? 0,
            ]);
        }
        $now = now()->toIso8601String();
        $this->documents->set($studentPath, [
            'examId' => $examId,
            'uid' => $uid,
            'studentId' => (string) ($user['studentId'] ?? $uid),
            'subject' => $exam['subject'] ?? null,
            'teacher' => $exam['creator'] ?? $exam['teacher'] ?? $exam['createdBy'] ?? null,
            'teacherId' => $exam['teacherId'] ?? null,
            'classId' => $exam['classId'] ?? null,
            'program' => $exam['program'] ?? null,
            'yearBlock' => $exam['yearBlock'] ?? null,
            'startTime' => $exam['startTime'] ?? null,
            'endTime' => $exam['endTime'] ?? null,
            'monitoringEnabled' => $exam['monitoringEnabled'] ?? false,
            'status' => 'in-progress',
            'isActive' => true,
            'currentIndex' => $current['currentIndex'] ?? 0,
            'startedAt' => $current['startedAt'] ?? $now,
            'createdAt' => $current['createdAt'] ?? $now,
            'updatedAt' => $now,
        ], true);

        return response()->json([
            'success' => true,
            'examId' => $examId,
            'currentIndex' => $current['currentIndex'] ?? 0,
        ]);
    }

    private function timestampMillis(mixed $value): ?int
    {
        if (is_numeric($value)) {
            return (int) $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp * 1000;
    }

    public function saveAnswer(Request $request, string $examId): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->requireRole($uid, ['student']);
        $examId = $this->id($examId, 'examId');
        $validated = $request->validate([
            'questionId' => ['required', 'string', 'max:200', 'not_regex:/\//'],
            'answer' => ['present'],
            'question' => ['nullable', 'string'],
            'displayIndex' => ['nullable', 'integer', 'min:0'],
        ]);
        $exam = $this->document("exams/{$examId}");
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $student = $this->document($studentPath);
        if (! $this->isAssigned($user, $exam)
            || in_array($student['status'] ?? null, ['completed', 'incomplete'], true)) {
            abort(403, 'This exam attempt is not available.');
        }
        $order = $student['questionOrder'] ?? null;
        if (is_array($order) && (string) ($order[(int) ($student['currentIndex'] ?? 0)] ?? '') !== $validated['questionId']) {
            abort(412, 'Answers can only be saved for the current question.');
        }

        $this->documents->set("{$studentPath}/answers/{$validated['questionId']}", [
            'questionId' => $validated['questionId'],
            'question' => $validated['question'] ?? '',
            'answer' => $validated['answer'],
            'displayIndex' => $validated['displayIndex'] ?? null,
            'updatedAt' => now()->toIso8601String(),
        ], true);

        return response()->json(['success' => true]);
    }

    public function advanceQuestion(Request $request, string $examId): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->requireRole($uid, ['student']);
        $examId = $this->id($examId, 'examId');
        $nextIndex = filter_var($request->input('index'), FILTER_VALIDATE_INT);
        if ($nextIndex === false || $nextIndex < 1) {
            return response()->json(['error' => 'Invalid next question index.'], 422);
        }
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $student = $this->document($studentPath);
        $exam = $this->document("exams/{$examId}");
        if (! $this->isAssigned($user, $exam)
            || in_array($student['status'] ?? null, ['completed', 'incomplete'], true)) {
            abort(403, 'This exam attempt is not available.');
        }
        $currentIndex = (int) ($student['currentIndex'] ?? 0);
        $order = $student['questionOrder'] ?? [];
        $currentQuestionId = is_array($order) ? ($order[$currentIndex] ?? null) : null;
        if ($nextIndex !== $currentIndex + 1
            || ! $currentQuestionId
            || ! $this->documents->get("{$studentPath}/answers/{$currentQuestionId}")) {
            abort(412, 'Save the current answer before continuing.');
        }
        $this->documents->set($studentPath, ['currentIndex' => $nextIndex], true);

        return response()->json(['success' => true, 'currentIndex' => $nextIndex]);
    }

    private function saveQuestion(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->requireRole($uid, ['admin', 'teacher']);
        $validated = validator($data, [
            'examId' => ['required', 'string', 'max:200', 'not_regex:/\//'],
            'questionId' => ['nullable', 'string', 'max:200', 'not_regex:/\//'],
            'questionText' => ['required', 'string'],
            'options' => ['nullable', 'array'],
            'correctAnswer' => ['required'],
            'type' => ['required', 'string', 'max:64'],
        ])->validate();
        $examPath = 'exams/'.$validated['examId'];
        $exam = $this->document($examPath);
        $this->assertCanEditExam($user, $exam);
        $questionId = trim((string) ($validated['questionId'] ?? '')) ?: (string) Str::uuid();
        $answer = is_string($validated['correctAnswer'])
            ? $validated['correctAnswer']
            : json_encode($validated['correctAnswer'], JSON_THROW_ON_ERROR);

        $this->documents->set("{$examPath}/questions/{$questionId}", [
            'type' => $validated['type'],
            'questionText' => $validated['questionText'],
            'options' => $validated['options'] ?? [],
            'correctAnswer' => $this->encryptAnswer($answer),
            'updatedAt' => now()->toIso8601String(),
        ], true);

        return response()->json(['success' => true, 'questionId' => $questionId]);
    }

    private function loadExamQuestions(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->requireRole($uid, ['admin', 'teacher']);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $exam = $this->document("exams/{$examId}");
        if (strtolower((string) ($user['role'] ?? '')) === 'teacher'
            && (string) ($exam['teacherId'] ?? '') !== (string) ($user['ID'] ?? '')) {
            abort(403, 'This is not your exam.');
        }

        $questions = [];
        foreach ($this->documents->children("exams/{$examId}/questions") as $id => $question) {
            $questions[] = [
                'id' => $id,
                'type' => $question['type'] ?? null,
                'questionText' => $question['questionText'] ?? null,
                'options' => $question['options'] ?? [],
                'correctAnswer' => $this->decryptAnswer($question['correctAnswer'] ?? ''),
            ];
        }

        return response()->json(['questions' => $questions]);
    }

    private function getExamQuestion(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->requireRole($uid, ['student']);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $index = filter_var($data['index'] ?? null, FILTER_VALIDATE_INT);
        if ($index === false || $index < 0) {
            return response()->json(['error' => 'A valid examId and question index are required.'], 422);
        }
        $exam = $this->document("exams/{$examId}");
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $student = $this->document($studentPath);
        if (! $this->isAssigned($user, $exam)) {
            abort(403, 'You are not assigned to this exam.');
        }
        if (in_array(strtolower((string) ($student['status'] ?? '')), ['completed', 'incomplete'], true)
            || ($student['currentIndex'] ?? null) === 'stopped') {
            abort(412, 'This exam is no longer active.');
        }

        $questions = $this->documents->children("exams/{$examId}/questions");
        if ($questions->isEmpty()) {
            abort(404, 'No questions were found for this exam.');
        }
        $order = is_array($student['questionOrder'] ?? null)
            ? $student['questionOrder']
            : $this->questionOrder($questions->all());
        $pool = is_array($student['matchingPool'] ?? null) ? $student['matchingPool'] : [];
        $currentIndex = (int) ($student['currentIndex'] ?? 0);
        if ($index !== $currentIndex && $index !== $currentIndex + 1) {
            abort(412, 'Load the current or next question only.');
        }
        if ($index === $currentIndex + 1) {
            $previousId = $order[$currentIndex] ?? null;
            if (! $previousId || ! $this->documents->get("{$studentPath}/answers/{$previousId}")) {
                abort(412, 'Save your answer before continuing.');
            }
        }
        if (! isset($order[$index])) {
            abort(404, 'There are no more questions.');
        }
        $questionId = (string) $order[$index];
        $question = $questions->get($questionId);
        if (! $question) {
            abort(412, 'A question in the saved order is missing.');
        }
        if (! is_array($student['questionOrder'] ?? null) || ! is_array($student['matchingPool'] ?? null)) {
            $pool = [];
            foreach ($questions as $candidate) {
                if (in_array(strtolower((string) ($candidate['type'] ?? '')), ['matching', 'dropdown'], true)) {
                    $pool = array_merge($pool, is_array($candidate['options'] ?? null) ? $candidate['options'] : []);
                }
            }
            $pool = array_values(array_unique($pool));
            $this->documents->set($studentPath, ['questionOrder' => $order, 'matchingPool' => $pool], true);
        }
        $answer = $this->documents->get("{$studentPath}/answers/{$questionId}");

        return response()->json([
            'question' => [
                'id' => $questionId,
                'type' => strtolower((string) ($question['type'] ?? $question['kind'] ?? 'multiple-choice')),
                'questionText' => $question['questionText'] ?? $question['text'] ?? '',
                'options' => $question['options'] ?? $question['choices'] ?? [],
            ],
            'savedAnswer' => $answer['answer'] ?? null,
            'matchingPool' => $pool,
            'totalQuestions' => count($order),
            'index' => $index,
        ]);
    }

    private function questionOrder(array $questions): array
    {
        $buckets = [[], [], [], [], []];
        foreach ($questions as $id => $question) {
            $type = strtolower((string) ($question['type'] ?? $question['kind'] ?? 'multiple-choice'));
            $bucket = match ($type) {
                'true-false' => 0,
                'multiple-choice' => 1,
                'matching', 'dropdown' => 2,
                'checkbox' => 3,
                default => 4,
            };
            $buckets[$bucket][] = $id;
        }
        foreach ($buckets as &$bucket) {
            shuffle($bucket);
        }
        unset($bucket);

        return array_merge(...$buckets);
    }

    private function submitExam(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->requireRole($uid, ['student']);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $exam = $this->document("exams/{$examId}");
        if (! $this->isAssigned($user, $exam)) {
            abort(403, 'You are not assigned to this exam.');
        }
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $student = $this->document($studentPath);
        $answers = $this->documents->children("{$studentPath}/answers");
        $questions = $this->documents->children("exams/{$examId}/questions");
        $score = 0;
        foreach ($questions as $questionId => $question) {
            $correct = $this->decryptAnswer($question['correctAnswer'] ?? '');
            $actual = $answers->get($questionId)['answer'] ?? null;
            if ($actual !== null && mb_strtolower($this->answerText($actual)) === mb_strtolower($this->answerText($correct))) {
                $score++;
            }
        }
        $strikeCount = (int) ($student['cheatingCount'] ?? 0);
        $strikeLimit = $this->strikeLimit($exam);
        $status = ($data['forceIncomplete'] ?? false) === true
            || $answers->count() !== $questions->count()
            || $strikeCount > $strikeLimit
            ? 'incomplete'
            : 'completed';
        $result = [
            'score' => $score,
            'total' => $questions->count(),
            'submittedAt' => now()->toIso8601String(),
            'status' => $status,
            'isActive' => false,
            'lastHeartbeatAt' => now()->toIso8601String(),
            'updatedAt' => now()->toIso8601String(),
        ];
        if ($strikeCount > $strikeLimit) {
            $result['incompleteReason'] = "Automatically submitted because the strike limit was exceeded ({$strikeCount} strikes; limit {$strikeLimit}).";
        }
        $this->documents->set($studentPath, $result, true);

        return response()->json([
            'success' => true,
            'score' => $score,
            'total' => $questions->count(),
            'status' => $status,
            ...($result['incompleteReason'] ?? null ? ['incompleteReason' => $result['incompleteReason']] : []),
        ]);
    }

    private function submitForReview(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->requireRole($uid, ['teacher']);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $exam = $this->document("exams/{$examId}");
        if ((string) ($exam['teacherId'] ?? '') !== (string) ($user['ID'] ?? '')) {
            abort(403, 'This is not your exam.');
        }
        $count = $this->documents->children("exams/{$examId}/questions")->count();
        if ($count === 0) {
            abort(412, 'Add at least one question first.');
        }
        $this->assertCanEditExam($user, $exam);
        $this->documents->set("exams/{$examId}", [
            'approvalStatus' => 'pending',
            'submittedAt' => now()->toIso8601String(),
            'questionCount' => $count,
            'reviewNote' => '',
        ], true);
        $teacherUid = $this->teacherUid((string) ($exam['teacherId'] ?? ''));
        if ($teacherUid) {
            $this->clearUnreadChangeNotifications($teacherUid, $examId);
        }

        return response()->json(['ok' => true, 'questionCount' => $count]);
    }

    private function reviewExam(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $this->requireRole($uid, ['admin']);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $decision = (string) ($data['decision'] ?? '');
        $note = trim((string) ($data['note'] ?? ''));
        if (! in_array($decision, ['approve', 'changes_requested'], true)
            || ($decision === 'changes_requested' && $note === '')) {
            return response()->json(['error' => 'Invalid decision or missing review note.'], 422);
        }
        $exam = $this->document("exams/{$examId}");
        if (($exam['approvalStatus'] ?? null) !== 'pending') {
            abort(412, 'This exam is not waiting for review.');
        }
        $status = $decision === 'approve' ? 'approved' : 'changes_requested';
        $this->documents->set("exams/{$examId}", [
            'approvalStatus' => $status,
            'reviewNote' => $decision === 'approve' ? '' : $note,
            'reviewNoteSeen' => $decision === 'approve',
            'reviewedBy' => $uid,
            'reviewedAt' => now()->toIso8601String(),
        ], true);
        $this->notifyTeacherOfReview($examId, $exam, $decision, $note, $uid);

        return response()->json(['ok' => true, 'status' => $decision]);
    }

    private function markReviewNoteRead(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $user = $this->user($uid);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $exam = $this->document("exams/{$examId}");
        if (empty($user['ID']) || (string) ($exam['teacherId'] ?? '') !== (string) $user['ID']) {
            abort(403, 'This is not your exam.');
        }
        if (($exam['approvalStatus'] ?? null) !== 'changes_requested') {
            abort(412, 'This exam has no outstanding review note.');
        }
        $this->documents->set("exams/{$examId}", [
            'reviewNoteSeen' => true,
            'reviewNoteSeenAt' => now()->toIso8601String(),
        ], true);
        $this->clearUnreadChangeNotifications($uid, $examId);

        return response()->json(['ok' => true]);
    }

    private function clipUploadUrl(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $student = $this->document($studentPath);
        $parts = $data['parts'] ?? [];
        if (! is_array($parts)) {
            return response()->json(['error' => 'Clip parts must be an object.'], 422);
        }
        $requestedNumber = $data['clipNumber'] ?? null;
        $isReuse = $requestedNumber !== null;
        $number = $isReuse ? filter_var($requestedNumber, FILTER_VALIDATE_INT) : null;
        if (($isReuse && ($number === false || $number < 1 || $number > 30))
            || (($data['finalize'] ?? false) === true && ! $isReuse)) {
            return response()->json(['error' => 'Invalid clip number.'], 422);
        }
        $requestedParts = [];
        foreach ($parts as $kind => $mime) {
            $normalized = $this->clipKind((string) $kind);
            if (! $normalized) {
                continue;
            }
            $mime = strtolower((string) $mime);
            $requestedParts[$normalized] = in_array($mime, ['video/webm', 'video/mp4', 'image/jpeg'], true)
                ? $mime
                : 'video/webm';
        }
        $directKind = $this->clipKind((string) ($data['kind'] ?? ''));
        if ($directKind && ! isset($requestedParts[$directKind])) {
            $requestedParts[$directKind] = 'video/webm';
        }
        if ($requestedParts === []) {
            return response()->json(['error' => 'No supported clip parts requested.'], 422);
        }

        $number = DB::transaction(function () use ($studentPath, $isReuse, $number): int {
            DB::table('firestore_documents')->where('path', $studentPath)->lockForUpdate()->first();
            $currentStudent = $this->document($studentPath);
            $currentCount = (int) ($currentStudent['cheatClipCount'] ?? 0);
            if ($isReuse) {
                if ($number > $currentCount) {
                    abort(403, 'Clip does not belong to this student.');
                }
                if (! $this->documents->get("{$studentPath}/cheatClips/{$number}")) {
                    abort(404, 'Clip not found.');
                }

                return (int) $number;
            }
            if ($currentCount >= 30) {
                abort(429, 'Clip limit reached.');
            }
            $nextNumber = $currentCount + 1;
            $this->documents->set($studentPath, ['cheatClipCount' => $nextNumber], true);

            return $nextNumber;
        });
        $uploads = [];
        $files = [];
        foreach ($requestedParts as $normalized => $mime) {
            $extension = match ($mime) {
                'video/mp4' => 'mp4',
                'image/jpeg' => 'jpg',
                default => 'webm',
            };
            $fileName = "clip_{$number}_{$normalized}.{$extension}";
            $path = "exam_video/{$examId}/{$uid}/{$fileName}";
            $uploads[$normalized] = [
                'filePath' => $path,
                'fileName' => $fileName,
                'uploadUrl' => url('/api/uploads/'.$path),
                'contentType' => $mime,
                'maxBytes' => 2 * 1024 * 1024,
            ];
            $files[$normalized] = ['path' => $path, 'fileName' => $fileName];
        }
        if (($data['finalize'] ?? false) === true) {
            foreach ($uploads as $upload) {
                if (! Storage::disk('local')->exists($upload['filePath'])) {
                    abort(412, 'An uploaded clip file is missing.');
                }
            }
        }
        $clipPath = "{$studentPath}/cheatClips/{$number}";
        $existingClip = $isReuse ? $this->documents->get($clipPath) : null;
        $backupFiles = is_array($existingClip['backupFiles'] ?? null)
            ? $existingClip['backupFiles']
            : [];
        foreach (($existingClip['files'] ?? []) as $kind => $existingFile) {
            $existingPath = $existingFile['path'] ?? null;
            if (isset($requestedParts[$kind])
                && $requestedParts[$kind] !== 'image/jpeg'
                && is_string($existingPath)
                && strtolower(pathinfo($existingPath, PATHINFO_EXTENSION)) === 'jpg') {
                $backupFiles[$kind] = $existingFile;
            }
        }
        $clipData = [
            'number' => $number,
            'cheatCount' => max(0, (int) ($data['cheatCount'] ?? 0)),
            'startCheatCount' => (int) ($data['startCheatCount'] ?? $data['cheatCount'] ?? 0),
            'endCheatCount' => (int) ($data['endCheatCount'] ?? $data['cheatCount'] ?? 0),
            'files' => $files,
            'occurredAt' => now()->toIso8601String(),
            'updatedAt' => now()->toIso8601String(),
        ];
        if ($backupFiles !== []) {
            $clipData['backupFiles'] = $backupFiles;
        }
        if (! $isReuse) {
            $clipData['createdAt'] = now()->toIso8601String();
        }
        $this->documents->set($clipPath, $clipData, true);

        if (($data['finalize'] ?? false) === true) {
            return response()->json(['clipNumber' => $number, 'finalized' => true]);
        }

        return response()->json([
            'clipNumber' => $number,
            'cheatCount' => max(0, (int) ($data['cheatCount'] ?? 0)),
            'maxBytes' => 2 * 1024 * 1024,
            'uploads' => $uploads,
        ]);
    }

    private function clipKind(string $kind): ?string
    {
        return match (strtolower(trim($kind))) {
            'screen', 'screen-record', 'screen_record', 'screenrecord' => 'screen',
            'camera', 'cam', 'webcam' => 'camera',
            default => null,
        };
    }

    private function snapshotUploadUrl(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $examId = $this->id($data['examId'] ?? null, 'examId');
        $number = filter_var($data['snapshotNumber'] ?? null, FILTER_VALIDATE_INT);
        if ($number === false || $number < 1 || ! is_array($data['parts'] ?? null)) {
            return response()->json(['error' => 'Invalid snapshot number or parts.'], 422);
        }
        $studentPath = "examResults/{$examId}/students/{$uid}";
        $this->document($studentPath);
        $uploads = [];
        $files = [];
        foreach ($data['parts'] as $kind => $_mime) {
            if (! in_array($kind, ['camera', 'webcam', 'screen', 'screen-record', 'screen_record'], true)) {
                continue;
            }
            $normalized = str_contains($kind, 'screen') ? 'screen' : 'camera';
            $fileName = "snapshot_{$number}_{$normalized}.jpg";
            $path = "exam_snapshots/{$examId}/{$uid}/{$fileName}";
            $uploads[$normalized] = [
                'filePath' => $path,
                'fileName' => $fileName,
                'uploadUrl' => url('/api/uploads/'.$path),
                'contentType' => 'image/jpeg',
                'maxBytes' => 1024 * 1024,
            ];
            $files[$normalized] = ['path' => $path, 'fileName' => $fileName];
        }
        if ($uploads === []) {
            return response()->json(['error' => 'No supported snapshot parts requested.'], 422);
        }
        $this->documents->set("{$studentPath}/examSnapshots/{$number}", [
            'number' => $number,
            'files' => $files,
            'occurredAt' => now()->toIso8601String(),
            'capturedAt' => now()->toIso8601String(),
        ]);

        return response()->json([
            'snapshotNumber' => $number,
            'maxBytes' => 1024 * 1024,
            'uploads' => $uploads,
        ]);
    }

    private function assertCanEditExam(array $user, array $exam): void
    {
        if (strtolower((string) ($user['role'] ?? '')) === 'teacher') {
            if (! isset($user['ID']) || (string) $exam['teacherId'] !== (string) $user['ID']) {
                abort(403, 'This is not your exam.');
            }
            $approval = strtolower((string) ($exam['approvalStatus'] ?? 'draft'));
            if (! in_array($approval, ['draft', 'changes_requested'], true) || $this->examEnded($exam)) {
                abort(412, 'Questions are locked after submission or when the exam is finished.');
            }
        }
    }

    private function examEnded(array $exam): bool
    {
        return in_array(strtolower((string) ($exam['status'] ?? '')), ['finished', 'finish', 'completed', 'complete'], true)
            || (isset($exam['endTime']) && strtotime((string) $exam['endTime']) !== false
                && strtotime((string) $exam['endTime']) <= now()->timestamp);
    }

    private function isAssigned(array $user, array $exam): bool
    {
        $classId = (string) ($exam['classId'] ?? '');
        if ($classId !== '') {
            $class = $this->documents->get("classes/{$classId}");
            if (! $class || in_array(strtolower((string) ($class['status'] ?? '')), ['inactive', 'archived'], true)) {
                return false;
            }
            if (! empty($class['program'])) {
                $program = $this->documents->get('programs/'.(string) $class['program']);
                if ($program && ($program['active'] ?? true) === false) {
                    return false;
                }
            }
            $classIds = array_map('strval', is_array($user['classIds'] ?? null) ? $user['classIds'] : []);

            return in_array($classId, $classIds, true) || (string) ($user['classId'] ?? '') === $classId;
        }
        $program = (string) ($exam['program'] ?? '');
        $yearBlock = (string) ($exam['yearBlock'] ?? '');
        if ($program === '' || $yearBlock === '') {
            return false;
        }
        $pairs = is_array($user['programYearBlocks'] ?? null) ? $user['programYearBlocks'] : [];
        foreach ($pairs as $pair) {
            if (is_array($pair)
                && count($pair) === 2
                && ($pair['programCode'] ?? null) === $program
                && ($pair['yearBlock'] ?? null) === $yearBlock) {
                return true;
            }
        }
        $programCodes = array_map('strval', is_array($user['programCodes'] ?? null) ? $user['programCodes'] : []);
        $yearBlocks = array_map('strval', is_array($user['yearBlocks'] ?? null) ? $user['yearBlocks'] : []);
        $hasProgram = in_array($program, $programCodes, true) || (string) ($user['programCode'] ?? '') === $program;
        $hasYear = in_array($yearBlock, $yearBlocks, true) || (string) ($user['yearBlock'] ?? '') === $yearBlock;

        return $hasProgram && $hasYear;
    }

    private function strikeLimit(array $exam): int
    {
        $limit = filter_var($exam['strikeLimit'] ?? null, FILTER_VALIDATE_INT);

        return $limit !== false && $limit >= 1 && $limit <= 50 ? $limit : 50;
    }

    private function answerText(mixed $answer): string
    {
        if (is_array($answer)) {
            return implode(',', array_map(
                fn (mixed $value): string => is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR),
                $answer,
            ));
        }

        return is_scalar($answer) ? (string) $answer : '';
    }

    private function teacherUid(string $teacherId): ?string
    {
        foreach ($this->documents->children('users') as $uid => $user) {
            if ((string) ($user['ID'] ?? '') === $teacherId
                && strtolower((string) ($user['role'] ?? '')) === 'teacher') {
                return (string) $uid;
            }
        }

        return null;
    }

    private function notifyTeacherOfReview(string $examId, array $exam, string $decision, string $note, string $reviewerUid): void
    {
        $teacherUid = $this->teacherUid((string) ($exam['teacherId'] ?? ''));
        if (! $teacherUid) {
            return;
        }
        $approved = $decision === 'approve';
        $subject = (string) ($exam['subject'] ?? 'Untitled exam');
        $notificationId = (string) Str::uuid();
        $this->documents->set("users/{$teacherUid}/notifications/{$notificationId}", [
            'type' => $approved ? 'exam_approved' : 'exam_changes_requested',
            'examId' => $examId,
            'subject' => $subject,
            'title' => $approved ? 'Exam approved' : 'Changes requested',
            'message' => $approved
                ? "\"{$subject}\" was approved and will be released to students at the scheduled time."
                : "\"{$subject}\" was sent back. Fix the admin's notes and submit it again.",
            'note' => $approved ? '' : $note,
            'read' => false,
            'createdAt' => now()->toIso8601String(),
            'reviewedBy' => $reviewerUid,
        ]);
    }

    private function clearUnreadChangeNotifications(string $teacherUid, string $examId): void
    {
        foreach ($this->documents->children("users/{$teacherUid}/notifications") as $notificationId => $notification) {
            if (($notification['examId'] ?? null) === $examId
                && ($notification['read'] ?? false) !== true
                && ($notification['type'] ?? null) === 'exam_changes_requested') {
                $this->documents->set("users/{$teacherUid}/notifications/{$notificationId}", [
                    'read' => true,
                    'readAt' => now()->toIso8601String(),
                ], true);
            }
        }
    }

    private function id(mixed $value, string $name): string
    {
        if (! is_string($value)
            || trim($value) === ''
            || strlen($value) > 200
            || str_contains($value, '/')
            || str_contains($value, '\\')
            || in_array(trim($value), ['.', '..'], true)) {
            abort(422, "Invalid {$name}.");
        }

        return trim($value);
    }

    private function isOwnUploadPath(string $uid, string $path): bool
    {
        return preg_match('~^(exam_video|exam_snapshots)/[A-Za-z0-9._-]{1,200}/'
            .preg_quote($uid, '~').'/[A-Za-z0-9._-]{1,255}$~', $path) === 1;
    }

    private function encryptAnswer(string $plainText): string
    {
        $secret = (string) config('app.exam_key');
        if (! preg_match('/^[a-fA-F0-9]{64}$/', $secret)) {
            abort(503, 'EXAM_KEY_HEX must be set to a 64-character hexadecimal key.');
        }
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt($plainText, 'aes-256-cbc', hex2bin($secret), OPENSSL_RAW_DATA, $iv);
        if ($encrypted === false) {
            abort(500, 'Could not encrypt the exam answer.');
        }

        return base64_encode($iv).':'.base64_encode($encrypted);
    }

    private function decryptAnswer(string $cipherText): string
    {
        $parts = explode(':', $cipherText, 2);
        if (count($parts) !== 2) {
            return $cipherText;
        }
        $secret = (string) config('app.exam_key');
        if (! preg_match('/^[a-fA-F0-9]{64}$/', $secret)) {
            abort(503, 'EXAM_KEY_HEX must be set to a 64-character hexadecimal key.');
        }
        $iv = base64_decode($parts[0], true);
        $encrypted = base64_decode($parts[1], true);
        if ($iv === false || strlen($iv) !== 16 || $encrypted === false) {
            return $cipherText;
        }
        $plainText = openssl_decrypt($encrypted, 'aes-256-cbc', hex2bin($secret), OPENSSL_RAW_DATA, $iv);

        return $plainText === false ? $cipherText : $plainText;
    }
}
