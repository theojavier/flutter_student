<?php

namespace Tests\Feature;

use App\Services\DocumentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FirebaseFunctionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_named_gaze_inference_function_proxies_authenticated_requests(): void
    {
        Http::preventStrayRequests();
        config([
            'services.gaze_inference.url' => 'https://inference.example.test',
            'services.gaze_inference.api_key' => 'internal-test-key',
            'services.gaze_inference.timeout' => 10,
        ]);
        Http::fake([
            'https://inference.example.test/infer' => Http::response([
                'inputShape' => [1, 128, 128, 3],
                'inputSize' => 128,
                'inputLayout' => 'NHWC',
                'outputShape' => [1, 1, 44],
                'modelVersion' => 'test-model.tflite',
            ]),
        ]);
        $token = $this->makeToken('gaze-api-student');

        $this->withToken($token)->postJson('/api/functions/test_model_api_mediapipe_and_yolo', [
            'data' => ['operation' => 'info'],
        ])->assertOk()
            ->assertJsonPath('inputLayout', 'NHWC')
            ->assertJsonPath('modelVersion', 'test-model.tflite');

        Http::assertSent(
            fn (Request $request): bool => $request->url() === 'https://inference.example.test/infer' &&
                $request->hasHeader('X-API-Key', 'internal-test-key') &&
                $request['operation'] === 'info',
        );
    }

    public function test_named_gaze_inference_function_rejects_unauthenticated_or_invalid_requests(): void
    {
        $this->postJson('/api/functions/test_model_api_mediapipe_and_yolo', [
            'data' => ['operation' => 'info'],
        ])->assertUnauthorized();

        $token = $this->makeToken('gaze-api-invalid-student');
        $this->withToken($token)->postJson('/api/functions/test_model_api_mediapipe_and_yolo', [
            'data' => ['operation' => 'unknown'],
        ])->assertUnprocessable();
    }

    public function test_named_gaze_inference_function_reports_an_unavailable_service(): void
    {
        Http::preventStrayRequests();
        config([
            'services.gaze_inference.url' => 'https://inference.example.test',
            'services.gaze_inference.api_key' => 'internal-test-key',
            'services.gaze_inference.timeout' => 10,
        ]);
        Http::fake([
            'https://inference.example.test/infer' => Http::failedConnection(),
        ]);
        $token = $this->makeToken('gaze-api-offline-student');

        $this->withToken($token)->postJson('/api/functions/test_model_api_mediapipe_and_yolo', [
            'data' => ['operation' => 'info'],
        ])->assertStatus(503)
            ->assertJsonPath('error', 'Gaze inference service is unavailable.');
    }

    public function test_student_login_returns_a_hashed_server_side_bearer_token(): void
    {
        app(DocumentStore::class)->set('users/student-1', [
            'UID' => 'student-1',
            'studentId' => 'S-100',
            'email' => 'student@example.test',
            'role' => 'student',
        ]);
        DB::table('firebase_accounts')->insert([
            'uid' => 'student-1',
            'email' => 'student@example.test',
            'password' => Hash::make('safe-password'),
            'role' => 'student',
            'student_id' => 'S-100',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/functions/loginWithStudentId', [
            'data' => [
                'studentId' => 'S-100',
                'password' => 'safe-password',
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('uid', 'student-1')
            ->assertJsonStructure(['accessToken']);
        $token = $response->json('accessToken');
        $this->assertNotEmpty($token);
        $this->assertDatabaseHas('api_tokens', [
            'uid' => 'student-1',
            'token_hash' => hash('sha256', $token),
        ]);
    }

    public function test_gaze_calibration_is_private_to_the_authenticated_user(): void
    {
        $token = $this->makeToken('student-1');
        $calibration = [
            'version' => 4,
            'inferenceMode' => 'api',
            'geometryOk' => true,
            'headBase' => ['yaw' => 0.1, 'pitch' => 0.2, 'roll' => -0.1],
            'modelQuad' => ['a' => 1],
            'modelLin' => ['a' => 1],
            'rows' => [$this->gazeSample()],
        ];

        $this->withToken($token)->postJson('/api/functions/saveGazeCalibration', [
            'data' => [
                'platform' => 'pc',
                'calibrationData' => $calibration,
                'learningSamples' => [$this->gazeSample()],
            ],
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('learningSampleCount', 1)
            ->assertJsonPath('calibrationCount', 1);

        $this->withToken($token)->postJson('/api/functions/getGazeCalibration', [
            'data' => ['platform' => 'pc'],
        ])->assertOk()
            ->assertJsonPath('exists', true)
            ->assertJsonPath('platform', 'pc')
            ->assertJsonPath('learningSampleCount', 1)
            ->assertJsonPath('calibrationData.headBase.yaw', 0.1)
            ->assertJsonPath('calibrationData.headBase.roll', -0.1);

        $this->withToken($token)->postJson('/api/functions/getGazeCalibrationStatus', [
            'data' => [],
        ])->assertOk()
            ->assertJsonPath('pc.calibrated', true)
            ->assertJsonPath('mobile.calibrated', false);

        $this->assertNull(app(DocumentStore::class)->get('users/another-user/gazeCalibration/pc'));
    }

    public function test_gaze_position_sweep_learning_keeps_all_five_samples_and_gate_metadata(): void
    {
        $token = $this->makeToken('student-1');
        app(DocumentStore::class)->set('users/student-1/gazeCalibration/pc', [
            'calibrationData' => ['version' => 4],
            'learningSamples' => [],
        ]);
        $samples = [];
        foreach ([
            [0.50, 0.50],
            [0.43, 0.50],
            [0.57, 0.50],
            [0.50, 0.43],
            [0.50, 0.57],
        ] as $index => [$cx, $cy]) {
            $sample = $this->gazeSample();
            $sample['cx'] = $cx;
            $sample['cy'] = $cy;
            $sample['source'] = 'recording-icon-position-sweep';
            $sample['gate'] = $index === 0;
            $samples[] = $sample;
        }

        $this->withToken($token)->postJson('/api/functions/addGazeLearning', [
            'data' => [
                'platform' => 'pc',
                'examId' => 'exam-position-sweep',
                'samples' => $samples,
            ],
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('added', 5)
            ->assertJsonPath('learningSampleCount', 5);

        $record = app(DocumentStore::class)->get('users/student-1/gazeCalibration/pc');
        $this->assertCount(5, $record['learningSamples']);
        $this->assertSame(
            ['recording-icon-position-sweep'],
            array_values(array_unique(array_column($record['learningSamples'], 'source'))),
        );
        $this->assertSame(
            ['exam-position-sweep'],
            array_values(array_unique(array_column($record['learningSamples'], 'examId'))),
        );
        $this->assertNotEmpty(array_filter(
            $record['learningSamples'],
            fn (array $sample): bool => ($sample['gate'] ?? false) === true,
        ));
    }

    public function test_gaze_learning_rejects_out_of_range_targets(): void
    {
        $token = $this->makeToken('student-1');
        $sample = $this->gazeSample();
        $sample['sx'] = 1.1;

        $this->withToken($token)->postJson('/api/functions/addGazeLearning', [
            'data' => ['platform' => 'pc', 'samples' => [$sample]],
        ])->assertUnprocessable();
    }

    public function test_gaze_api_rejects_missing_or_invalid_tokens(): void
    {
        $this->postJson('/api/functions/getGazeCalibration', [
            'data' => ['platform' => 'pc'],
        ])->assertUnauthorized();

        $this->withToken('not-a-valid-token')->postJson('/api/functions/getGazeCalibration', [
            'data' => ['platform' => 'pc'],
        ])->assertUnauthorized();
    }

    public function test_profile_image_requires_access_and_returns_the_private_file(): void
    {
        app(DocumentStore::class)->set('users/student-1', [
            'UID' => 'student-1',
            'role' => 'student',
            'studentId' => 'S-100',
            'profileImage' => 'https://firebasestorage.googleapis.com/v0/b/example/o/profileImages%2FS-100.jpg?alt=media',
        ]);
        Storage::fake('local');
        Storage::disk('local')->put('profileImages/S-100.jpg', 'private image');
        $studentToken = $this->makeToken('student-1');
        $otherStudentToken = $this->makeToken('student-2');

        $this->get('/api/media/profile-images/student-1')->assertUnauthorized();

        $this->withToken($studentToken)->get('/api/media/profile-images/student-1')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertStreamedContent('private image');

        $this->withToken($otherStudentToken)->get('/api/media/profile-images/student-1')
            ->assertNotFound();
    }

    public function test_admin_and_assigned_teacher_can_view_student_profile_images(): void
    {
        app(DocumentStore::class)->set('users/student-1', [
            'UID' => 'student-1',
            'role' => 'student',
            'studentId' => 'S-100',
            'classIds' => ['class-1'],
            'profileImage' => 'https://firebasestorage.googleapis.com/v0/b/example/o/profileImages%2FS-100.jpg?alt=media',
        ]);
        app(DocumentStore::class)->set('users/teacher-1', [
            'UID' => 'teacher-1',
            'role' => 'teacher',
        ]);
        app(DocumentStore::class)->set('users/admin-1', [
            'UID' => 'admin-1',
            'role' => 'admin',
        ]);
        app(DocumentStore::class)->set('classes/class-1', [
            'adviserId' => 'teacher-1',
            'status' => 'active',
        ]);
        Storage::fake('local');
        Storage::disk('local')->put('profileImages/S-100.jpg', 'private image');

        $this->withToken($this->makeToken('teacher-1'))
            ->get('/api/media/profile-images/student-1')
            ->assertOk();
        $this->withToken($this->makeToken('admin-1'))
            ->get('/api/media/profile-images/student-1')
            ->assertOk();
    }

    public function test_face_reference_api_reads_and_only_allows_write_once_for_owner(): void
    {
        app(DocumentStore::class)->set('users/student-1', [
            'UID' => 'student-1',
            'role' => 'student',
        ]);
        Storage::fake('local');
        Storage::disk('local')->put('face-references/student-1/reference.jpg', "\xFF\xD8\xFFreference");
        $ownerToken = $this->makeToken('student-1');
        $otherToken = $this->makeToken('student-2');

        $this->withToken($ownerToken)->getJson('/api/face-reference')
            ->assertOk()
            ->assertJsonPath('exists', true)
            ->assertJsonPath('jpegBase64', base64_encode("\xFF\xD8\xFFreference"));

        $this->withToken($otherToken)->getJson('/api/face-reference')
            ->assertOk()
            ->assertJsonPath('exists', false);

        $newPhoto = "\xFF\xD8\xFFnew-photo";
        $this->withToken($otherToken)->postJson('/api/face-reference', [
            'jpegBase64' => base64_encode($newPhoto),
        ])->assertCreated()->assertJsonPath('success', true);
        Storage::disk('local')->assertExists('face-references/student-2/reference.jpg');

        $this->withToken($ownerToken)->postJson('/api/face-reference', [
            'jpegBase64' => base64_encode($newPhoto),
        ])->assertStatus(409);
    }

    public function test_document_merge_replaces_arrays_and_merges_nested_maps(): void
    {
        $documents = app(DocumentStore::class);
        $documents->set('users/student-1', [
            'classIds' => ['class-a', 'class-b'],
            'profile' => ['firstName' => 'Before', 'lastName' => 'Student'],
        ]);
        $documents->set('users/student-1', [
            'classIds' => ['class-c'],
            'profile' => ['firstName' => 'After'],
        ], true);

        $this->assertSame([
            'classIds' => ['class-c'],
            'profile' => ['firstName' => 'After', 'lastName' => 'Student'],
        ], $documents->get('users/student-1'));
    }

    public function test_firestore_import_command_imports_json_chunks_from_a_directory(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'firestore-import-'.Str::uuid();
        File::makeDirectory($directory);

        try {
            file_put_contents($directory.DIRECTORY_SEPARATOR.'chunk-000002.json', json_encode([
                'exams/exam-1' => ['title' => 'Exam'],
            ], JSON_THROW_ON_ERROR));
            file_put_contents($directory.DIRECTORY_SEPARATOR.'chunk-000001.json', json_encode([
                'users/student-1' => ['UID' => 'student-1'],
            ], JSON_THROW_ON_ERROR));

            $this->artisan('firestore:import-json', ['file' => $directory])
                ->expectsOutputToContain('Imported 2 Firestore documents.')
                ->assertExitCode(0);

            $this->assertDatabaseHas('firestore_documents', ['path' => 'users/student-1']);
            $this->assertDatabaseHas('firestore_documents', ['path' => 'exams/exam-1']);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_firebase_auth_import_creates_accounts_with_one_time_passwords_and_skips_conflicts(): void
    {
        app(DocumentStore::class)->set('users/firebase-student', [
            'UID' => 'firebase-student',
            'email' => 'student@example.test',
            'role' => 'student',
            'studentId' => 'S-100',
        ]);
        app(DocumentStore::class)->set('users/firebase-admin', [
            'UID' => 'firebase-admin',
            'email' => 'admin@example.test',
            'role' => 'admin',
            'ID' => 'A-100',
        ]);
        app(DocumentStore::class)->set('users/firebase-disabled', [
            'UID' => 'firebase-disabled',
            'email' => 'disabled@example.test',
            'role' => 'student',
            'studentId' => 'S-200',
        ]);
        DB::table('firebase_accounts')->insert([
            'uid' => 'local-admin',
            'email' => 'admin@example.test',
            'password' => Hash::make('existing-password'),
            'role' => 'admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'firebase-auth-'.Str::uuid().'.json';
        $passwordFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'firebase-passwords-'.Str::uuid().'.csv';
        file_put_contents($authFile, json_encode([
            ['uid' => 'firebase-student', 'email' => 'student@example.test', 'disabled' => false],
            ['uid' => 'firebase-admin', 'email' => 'admin@example.test', 'disabled' => false],
            ['uid' => 'firebase-disabled', 'email' => 'disabled@example.test', 'disabled' => true],
        ], JSON_THROW_ON_ERROR));

        try {
            $this->artisan('auth:import-firebase-users', [
                'file' => $authFile,
                'passwordFile' => $passwordFile,
            ])->expectsOutputToContain('Imported 1 Firebase Auth accounts with unique temporary passwords.')
                ->expectsOutputToContain('disabled: 1, email_conflict: 1')
                ->assertExitCode(0);

            $account = DB::table('firebase_accounts')->where('uid', 'firebase-student')->first();
            $this->assertNotNull($account);
            $this->assertTrue((bool) $account->is_active);
            $this->assertTrue((bool) $account->must_change_password);
            $this->assertDatabaseMissing('firebase_accounts', ['uid' => 'firebase-disabled']);
            $this->assertDatabaseHas('firebase_accounts', ['uid' => 'local-admin']);

            $passwordRows = array_map('str_getcsv', file($passwordFile, FILE_IGNORE_NEW_LINES));
            $this->assertSame(
                'firebase-student',
                $passwordRows[1][0],
            );
            $this->assertTrue(Hash::check($passwordRows[1][4], $account->password));
        } finally {
            if (is_file($authFile)) {
                unlink($authFile);
            }
            if (is_file($passwordFile)) {
                unlink($passwordFile);
            }
        }
    }

    public function test_imported_user_must_change_temporary_password_before_using_other_endpoints(): void
    {
        DB::table('firebase_accounts')->insert([
            'uid' => 'temp-user',
            'email' => 'temp@example.test',
            'password' => Hash::make('temporary-pass'),
            'role' => 'student',
            'is_active' => true,
            'must_change_password' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $token = $this->makeToken('temp-user');

        $this->withToken($token)->postJson('/api/functions/getGazeCalibration', [
            'data' => ['platform' => 'pc'],
        ])->assertForbidden()
            ->assertJsonPath('code', 'password_change_required');

        $this->withToken($token)->postJson('/api/functions/changeOwnPassword', [
            'data' => [
                'currentPassword' => 'temporary-pass',
                'newPassword' => 'new-secure-pass',
            ],
        ])->assertOk()->assertJsonPath('mustChangePassword', false);

        $this->assertFalse((bool) DB::table('firebase_accounts')
            ->where('uid', 'temp-user')
            ->value('must_change_password'));
        $this->assertTrue(Hash::check(
            'new-secure-pass',
            DB::table('firebase_accounts')->where('uid', 'temp-user')->value('password'),
        ));
        $this->withToken($token)->postJson('/api/functions/getGazeCalibration', [
            'data' => ['platform' => 'pc'],
        ])->assertOk();
    }

    public function test_exam_answer_workflow_saves_progress_and_submits_a_score(): void
    {
        $documents = app(DocumentStore::class);
        $documents->set('users/student-1', [
            'UID' => 'student-1',
            'role' => 'student',
            'classIds' => ['class-1'],
        ]);
        $documents->set('classes/class-1', ['status' => 'active']);
        $documents->set('exams/exam-1', [
            'classId' => 'class-1',
            'status' => 'ongoing',
            'approvalStatus' => 'approved',
            'monitoringEnabled' => true,
            'startTime' => now()->subMinute()->toIso8601String(),
            'endTime' => now()->addHour()->toIso8601String(),
        ]);
        $documents->set('exams/exam-1/questions/question-1', [
            'type' => 'multiple-choice',
            'questionText' => 'First question',
            'options' => ['A', 'B'],
            'correctAnswer' => 'A',
        ]);
        $documents->set('exams/exam-1/questions/question-2', [
            'type' => 'multiple-choice',
            'questionText' => 'Second question',
            'options' => ['C', 'D'],
            'correctAnswer' => 'C',
        ]);
        $token = $this->makeToken('student-1');

        $this->withToken($token)->postJson('/api/exams/exam-1/start')->assertOk();
        $firstQuestion = $this->withToken($token)->postJson('/api/functions/getExamQuestion', [
            'data' => ['examId' => 'exam-1', 'index' => 0],
        ])->assertOk()->json('question');
        $this->withToken($token)->postJson('/api/exams/exam-1/answers', [
            'questionId' => $firstQuestion['id'],
            'answer' => $firstQuestion['options'][0],
        ])->assertOk();
        $this->withToken($token)->postJson('/api/exams/exam-1/advance', ['index' => 1])->assertOk();

        $secondQuestion = $this->withToken($token)->postJson('/api/functions/getExamQuestion', [
            'data' => ['examId' => 'exam-1', 'index' => 1],
        ])->assertOk()->json('question');
        $this->withToken($token)->postJson('/api/exams/exam-1/answers', [
            'questionId' => $secondQuestion['id'],
            'answer' => $secondQuestion['options'][0],
        ])->assertOk();

        $this->withToken($token)->postJson('/api/functions/submitExam', [
            'data' => ['examId' => 'exam-1'],
        ])->assertOk()
            ->assertJsonPath('score', 2)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('status', 'completed');
    }

    public function test_student_portal_reads_only_the_signed_in_students_classes_and_exams(): void
    {
        $documents = app(DocumentStore::class);
        $documents->set('users/student-1', [
            'UID' => 'student-1',
            'role' => 'student',
            'classIds' => ['class-1'],
        ]);
        $documents->set('users/student-2', [
            'UID' => 'student-2',
            'role' => 'student',
            'classIds' => ['class-2'],
        ]);
        $documents->set('programs/program-1', ['name' => 'Computer Science']);
        $documents->set('classes/class-1', [
            'subject' => 'Programming',
            'program' => 'program-1',
            'status' => 'active',
        ]);
        $documents->set('classes/class-2', ['subject' => 'Private class']);
        $documents->set('exams/exam-1', [
            'classId' => 'class-1',
            'subject' => 'Midterm',
            'approvalStatus' => 'approved',
            'startTime' => now()->toIso8601String(),
        ]);
        $documents->set('exams/exam-private', [
            'classId' => 'class-2',
            'subject' => 'Private exam',
            'approvalStatus' => 'approved',
        ]);
        $documents->set('examResults/exam-1/students/student-1', [
            'status' => 'in-progress',
        ]);
        $token = $this->makeToken('student-1');

        $this->withToken($token)->getJson('/api/student/profile')
            ->assertOk()
            ->assertJsonPath('profile.role', 'student');
        $this->withToken($token)->getJson('/api/student/classes')
            ->assertOk()
            ->assertJsonPath('classes.0.id', 'class-1')
            ->assertJsonPath('classes.0.programName', 'Computer Science');
        $this->withToken($token)->getJson('/api/student/classes/class-1')
            ->assertOk()
            ->assertJsonPath('class.subject', 'Programming')
            ->assertJsonPath('exams.0.id', 'exam-1')
            ->assertJsonPath('exams.0.attemptStatus', 'in-progress');
        $this->withToken($token)->getJson('/api/student/exams/exam-1')
            ->assertOk()
            ->assertJsonPath('exam.subject', 'Midterm')
            ->assertJsonPath('attempt.status', 'in-progress');
        $this->withToken($token)->getJson('/api/student/classes/class-2')->assertForbidden();
        $this->withToken($token)->getJson('/api/student/exams/exam-private')->assertForbidden();

        $documents->set('examResults/exam-1/students/student-1', [
            'status' => 'incomplete',
            'score' => 2,
            'total' => 4,
            'submittedAt' => '2026-11-21T05:01:55+00:00',
            'incompleteReason' => 'Strike limit exceeded.',
        ], true);
        $this->withToken($token)->getJson('/api/student/exams/exam-1')
            ->assertOk()
            ->assertJsonPath('attempt.status', 'incomplete')
            ->assertJsonPath('attempt.score', 2)
            ->assertJsonPath('attempt.total', 4)
            ->assertJsonPath('attempt.incompleteReason', 'Strike limit exceeded.');
    }

    public function test_student_dashboard_returns_only_assigned_approved_exams_and_own_results(): void
    {
        $documents = app(DocumentStore::class);
        $documents->set('users/student-1', [
            'role' => 'student',
            'studentId' => 'S-100',
            'classIds' => ['class-1'],
            'programCode' => 'CS',
            'yearBlock' => '3A',
        ]);
        $documents->set('classes/class-1', ['status' => 'active']);
        $documents->set('classes/class-2', ['status' => 'active']);
        $documents->set('exams/exam-1', [
            'classId' => 'class-1',
            'subject' => 'Midterm',
            'approvalStatus' => 'approved',
        ]);
        $documents->set('exams/exam-private', [
            'classId' => 'class-2',
            'subject' => 'Private exam',
            'approvalStatus' => 'approved',
        ]);
        $documents->set('exams/exam-pending', [
            'classId' => 'class-1',
            'subject' => 'Pending exam',
            'approvalStatus' => 'pending',
        ]);
        $documents->set('examResults/exam-1/students/student-1', [
            'status' => 'completed',
            'score' => 9,
            'total' => 10,
            'submittedAt' => '2026-11-20T10:00:00+00:00',
        ]);
        $documents->set('examResults/exam-private/students/another-student', [
            'status' => 'completed',
            'score' => 10,
        ]);
        $token = $this->makeToken('student-1');

        $this->withToken($token)->getJson('/api/student/dashboard')
            ->assertOk()
            ->assertJsonPath('profile.studentId', 'S-100')
            ->assertJsonCount(1, 'exams')
            ->assertJsonPath('exams.0.id', 'exam-1')
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.subject', 'Midterm')
            ->assertJsonPath('results.0.score', 9)
            ->assertJsonPath('results.0.status', 'completed')
            ->assertJsonPath('completedCount', 1);
    }

    public function test_student_notifications_are_created_from_assigned_approved_exams_and_can_be_read(): void
    {
        $documents = app(DocumentStore::class);
        $documents->set('users/student-1', [
            'role' => 'student',
            'classIds' => ['class-1'],
        ]);
        $documents->set('classes/class-1', ['status' => 'active']);
        $documents->set('classes/class-2', ['status' => 'active']);
        $documents->set('exams/exam-1', [
            'classId' => 'class-1',
            'subject' => 'Midterm',
            'approvalStatus' => 'approved',
            'createdAt' => '2026-11-20T10:00:00+00:00',
        ]);
        $documents->set('exams/exam-private', [
            'classId' => 'class-2',
            'subject' => 'Private exam',
            'approvalStatus' => 'approved',
        ]);
        $documents->set('exams/exam-pending', [
            'classId' => 'class-1',
            'subject' => 'Pending exam',
            'approvalStatus' => 'pending',
        ]);
        $token = $this->makeToken('student-1');

        $this->withToken($token)->getJson('/api/student/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.id', 'exam-1')
            ->assertJsonPath('notifications.0.subject', 'Midterm')
            ->assertJsonPath('notifications.0.read', false);

        $this->withToken($token)->postJson('/api/student/notifications/exam-1/read')
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame(
            true,
            $documents->get('users/student-1/notifications/exam-1')['read'],
        );

        $documents->set('users/student-1/notifications/legacy-notification', [
            'read' => false,
        ]);
        $this->withToken($token)->postJson('/api/student/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame(
            true,
            $documents->get('users/student-1/notifications/legacy-notification')['read'],
        );
    }

    public function test_start_exam_enforces_monitoring_and_scheduled_entry_window(): void
    {
        $documents = app(DocumentStore::class);
        $documents->set('users/student-1', [
            'UID' => 'student-1',
            'role' => 'student',
            'classIds' => ['class-1'],
        ]);
        $documents->set('classes/class-1', ['status' => 'active']);
        $documents->set('exams/exam-1', [
            'classId' => 'class-1',
            'monitoringEnabled' => false,
            'startTime' => now()->subMinute()->toIso8601String(),
            'endTime' => now()->addHour()->toIso8601String(),
        ]);
        $token = $this->makeToken('student-1');

        $this->withToken($token)->postJson('/api/exams/exam-1/start')->assertStatus(412);

        $documents->set('exams/exam-1', [
            'monitoringEnabled' => true,
            'startTime' => now()->addHour()->toIso8601String(),
        ], true);
        $this->withToken($token)->postJson('/api/exams/exam-1/start')->assertStatus(412);
    }

    public function test_clip_upload_must_be_present_before_finalization(): void
    {
        app(DocumentStore::class)->set('examResults/exam-1/students/student-1', [
            'status' => 'in-progress',
            'cheatClipCount' => 0,
        ]);
        $token = $this->makeToken('student-1');
        $parts = ['camera' => 'video/webm'];

        $this->withToken($token)->postJson('/api/functions/getCheatClipUploadUrl', [
            'data' => ['examId' => 'exam-1', 'parts' => ['camera' => 'image/jpeg']],
        ])->assertOk()->assertJsonPath('uploads.camera.fileName', 'clip_1_camera.jpg');

        $this->withToken($token)->postJson('/api/functions/getCheatClipUploadUrl', [
            'data' => ['examId' => 'exam-1', 'parts' => $parts, 'clipNumber' => 1],
        ])->assertOk()->assertJsonPath('clipNumber', 1);
        $clip = app(DocumentStore::class)->get('examResults/exam-1/students/student-1/cheatClips/1');
        $this->assertSame('clip_1_camera.webm', $clip['files']['camera']['fileName']);
        $this->assertSame('clip_1_camera.jpg', $clip['backupFiles']['camera']['fileName']);

        $this->withToken($token)->postJson('/api/functions/getCheatClipUploadUrl', [
            'data' => ['examId' => 'exam-1', 'parts' => $parts, 'clipNumber' => 1, 'finalize' => true],
        ])->assertStatus(412);

        Storage::fake('local');
        Storage::disk('local')->put('exam_video/exam-1/student-1/clip_1_camera.webm', 'video');
        $this->withToken($token)->postJson('/api/functions/getCheatClipUploadUrl', [
            'data' => ['examId' => 'exam-1', 'parts' => $parts, 'clipNumber' => 1, 'finalize' => true],
        ])->assertOk()->assertJsonPath('finalized', true);
    }

    private function makeToken(string $uid): string
    {
        DB::table('firebase_accounts')->insertOrIgnore([
            'uid' => $uid,
            'email' => "{$uid}@example.test",
            'password' => Hash::make('safe-password'),
            'role' => 'student',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $token = Str::random(80);
        DB::table('api_tokens')->insert([
            'id' => (string) Str::uuid(),
            'uid' => $uid,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    private function gazeSample(): array
    {
        return [
            'ox' => 0.1,
            'oy' => 0.2,
            'yaw' => 0.3,
            'pitch' => 0.4,
            'roll' => 0.5,
            'cx' => 0.6,
            'cy' => 0.7,
            'scale' => 1.0,
            'sx' => 0.5,
            'sy' => 0.5,
        ];
    }
}
