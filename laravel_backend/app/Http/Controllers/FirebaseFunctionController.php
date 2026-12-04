<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Functions\AuthFunctionsController;
use App\Http\Controllers\Functions\ExamFunctionsController;
use App\Http\Controllers\Functions\GazeFunctionsController;
use App\Http\Controllers\Functions\ProctorFunctionsController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FirebaseFunctionController extends Controller
{
    private const AUTH_FUNCTIONS = [
        'createUserWithRole',
        'deleteUser',
        'adminChangeUserPassword',
        'changeOwnPassword',
        'deleteImage',
        'renameProfileImage',
        'loginWithStudentId',
        'loginWithTeacherId',
        'loginWithAdminId',
        'resetAdminPasswordById',
        'resetPasswordById',
        'getExamCustomToken',
        'getTeacherClassStudents',
    ];

    private const EXAM_FUNCTIONS = [
        'saveQuestion',
        'loadExamQuestions',
        'getExamQuestion',
        'submitExam',
        'submitExamForReview',
        'reviewExam',
        'markReviewNoteRead',
    ];

    private const GAZE_FUNCTIONS = [
        'saveGazeCalibration',
        'getGazeCalibration',
        'addGazeLearning',
        'getGazeCalibrationStatus',
        'test_model_api_mediapipe_and_yolo',
    ];

    private const PROCTOR_FUNCTIONS = [
        'recordExamHeartbeat',
        'getExamStrikeCount',
        'registerExamStrike',
        'getExamOnlineStatus',
        'startExamMonitoring',
        'stopExamMonitoring',
        'markExamIncomplete',
        'markIncomplete',
        'reportProctorEvent',
        'updateCheatStats',
        'updateExamStatusesMonthly',
        'cleanupInactiveStudents',
    ];

    public function invoke(Request $request, string $name): JsonResponse
    {
        $data = $request->input('data', $request->all());
        if (! is_array($data)) {
            return response()->json(['error' => 'The data field must be an object.'], 422);
        }

        if (in_array($name, self::AUTH_FUNCTIONS, true)) {
            return app(AuthFunctionsController::class)->invoke($request, $name, $data);
        }
        if (in_array($name, self::EXAM_FUNCTIONS, true)) {
            return app(ExamFunctionsController::class)->invoke($request, $name, $data);
        }
        if (in_array($name, self::GAZE_FUNCTIONS, true)) {
            return app(GazeFunctionsController::class)->invoke($request, $name, $data);
        }
        if (in_array($name, self::PROCTOR_FUNCTIONS, true)) {
            return app(ProctorFunctionsController::class)->invoke($request, $name, $data);
        }
        if (in_array($name, [
            'getCheatClipUploadUrl',
            'getExamSnapshotUploadUrl',
        ], true)) {
            return app(ExamFunctionsController::class)->invoke($request, $name, $data);
        }

        return response()->json(['error' => "Unknown or non-callable function: {$name}"], 404);
    }

    public function upload(Request $request, string $path): JsonResponse
    {
        return app(ExamFunctionsController::class)->upload($request, $path);
    }

    public function download(Request $request, string $path): Response
    {
        return app(ExamFunctionsController::class)->download($request, $path);
    }
}
