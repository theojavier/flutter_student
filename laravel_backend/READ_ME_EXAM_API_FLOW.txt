Taking an exam with the Laravel Flutter app

Start with the right exam.html

There are two copies of exam.html in this repository:

- The Laravel Flutter app uses:
  larabel/flutter_student_laravel_client/assets/exam.html
- The older app at the repository root uses:
  assets/exam.html

Use the first file when working on the Laravel version. The root copy still
uses Firebase callables, so changing it will not update the Laravel exam page.
The spelling "larabel" is part of the existing folder name.

The Flutter app opens the Laravel exam.html in a WebView on mobile or an
iframe on web. Before the page starts, Flutter passes it the exam ID, student
ID, Laravel user ID, bearer token, API URL, and platform. The HTML uses those
values to load the exam, send answers, report proctoring information, and
notify Flutter when the student finishes.

Files used by the exam

These files are in larabel/flutter_student_laravel_client/assets:

- exam.html: exam screen, exam questions and answers, camera/proctoring flow,
  and requests to the Laravel API.
- gaze-inference-api.js: contains the setting that selects local or remote
  gaze inference. It also sends remote gaze requests to Laravel.
- gaze-core.js: shared gaze and face processing helpers.
- yolo-eye.js: runs eye/iris detection using the bundled TFLite model in local
  mode, or asks the inference API to run it in API mode.
- exam-gaze-block.js: collects gaze information during an exam and adds
  learning samples.
- gaze-metrics.js: calculates and reports gaze metrics for the exam.(where i test the accuracy)
- gaze-calibration.html: page for setting up gaze calibration.
- gaze-calibration.js: calibration workflow, including local/API inference
  selection.

The model files are in assets/model_1024, not beside the HTML files:
best_int8_640.tflite, best_fp32_640.tflite, best_w8a16_640.tflite,
best_w8a32_640.tflite, and eye_keypoint_names.json. The Flutter asset list in
pubspec.yaml packages the exam files and model files with the app.The model use in 
the software are meadiapipe and yolo most of hte other model are not use from how heavy 
or less accurate they are so i chose ./model_1024/best_w8a32_640.tflite to be in the Middle
of accuraty and lightweight ,YOLO model uses a 128 × 128 crop for inference.

The HTML pages also load browser libraries from jsDelivr. The device therefore
needs network access to load those libraries, as well as camera permission.
Keep the script load order in each HTML page intact: later scripts depend on
objects created by earlier ones.

Choosing local or API gaze inference

To switch gaze inference, edit this line near the top of
assets/gaze-inference-api.js:

  window.api_true = true;

Set it to false to use the local browser models:

  window.api_true = false;

The setting is a JavaScript boolean. Do not put true or false in quotes.
This switch only controls gaze/eye-model inference. It does not change where
the exam, answers, or proctor events are stored: those still go to Laravel.

In local mode, the Flutter app needs the bundled model files. In API mode,
Laravel must be able to reach the separate gaze inference service, and both
the service and Laravel need the same private API key. See
laravel_backend/inference_service/README.md for the Docker setup and the
GAZE_INFERENCE_URL, GAZE_INFERENCE_API_KEY, and GAZE_INFERENCE_TIMEOUT
settings. Do not put that service key in Flutter or browser code.

Calibration records the inference mode used. After changing this switch,
calibrate again in that mode; a calibration saved for local inference is not
accepted as an API-mode calibration, or vice versa.

What you need to run the Laravel version

1. Set up the backend in laravel_backend. Follow README.md there to install
   Composer dependencies, configure MySQL and .env, generate APP_KEY, and run
   migrations. Set EXAM_KEY_HEX as documented if the exam encryption
   functionality is in use.
2. Start the backend from laravel_backend:

     php artisan serve

   This normally serves the API at http://127.0.0.1:8000. For a phone or
   another computer, configure the Flutter app with an address that device
   can reach; 127.0.0.1 on a phone points to the phone itself.
3. Run the Flutter app from larabel/flutter_student_laravel_client and set
   its API base URL, for example:

     flutter run -d chrome --dart-define=LARAVEL_API_BASE_URL=http://127.0.0.1:8000

   Use an available mobile device/emulator instead of chrome for mobile
   testing. Enable camera permission for the app/browser. For Flutter web,
   set CORS_ALLOWED_ORIGINS in the backend .env to the exact web origin.
4. Sign in with an account that exists in Laravel, open an available exam,
   and complete gaze calibration on that device/platform before starting.
5. If window.api_true is true, also run the inference service and configure
   its URL and matching key in Laravel .env. If it is false, the bundled
   local eye model is used instead.

Laravel API request flow

The exam page gets its API URL and bearer token from Flutter's injected
session. Its window.httpsCallable helper is a small Laravel adapter, not the
Firebase SDK. For example, a call like:

  httpsCallable(functions, "getExamStrikeCount")({examId: "exam-123"})

becomes:

  POST {API_BASE_URL}/api/functions/getExamStrikeCount
  Authorization: Bearer {Laravel access token}
  Content-Type: application/json

  {"data":{"examId":"exam-123"}}

routes/api.php applies AuthenticateApiToken to the request.
FirebaseFunctionController reads the function name and sends it to the
appropriate handler. The bearer token identifies the student; the backend
checks the user's role and exam assignment before changing records.

GazeFunctionsController.php handles:

- getGazeCalibration, saveGazeCalibration, addGazeLearning, and
  getGazeCalibrationStatus for calibration and learning data.
- test_model_api_mediapipe_and_yolo for remote inference. The controller
  validates the input, then calls the configured inference service's /infer
  endpoint.

ProctorFunctionsController.php handles:

- recordExamHeartbeat, getExamStrikeCount, and registerExamStrike.
- reportProctorEvent and markExamIncomplete 
- getExamOnlineStatus, startExamMonitoring, and stopExamMonitoring.
- updateCheatStats, updateExamStatusesMonthly, and cleanupInactiveStudents
  for administrative or scheduled work.

Exam data is kept separately from gaze and proctoring. The page also uses
GET /api/student/exams/{examId}, POST /api/exams/{examId}/start,
POST /api/exams/{examId}/answers, and POST /api/exams/{examId}/advance.
Question loading and submission use callable-style endpoints such as
/api/functions/getExamQuestion and /api/functions/submitExam.

Where the backend saves data

Gaze and proctor controllers use DocumentStore. It keeps Firestore-style
document paths in the Laravel MySQL table firestore_documents. Examples:

  users/{uid}/gazeCalibration/{platform}
  examResults/{examId}/students/{uid}

Exam video and snapshot uploads go through ExamFunctionsController and are
stored on Laravel's private storage disk.

Useful files when changing this flow

- Flutter WebView/iframe setup:
  lib/pages/exams/exam_view_mobile.dart and exam_view_web.dart
- Laravel endpoint list:
  laravel_backend/routes/api.php
- Function-name routing:
  laravel_backend/app/Http/Controllers/FirebaseFunctionController.php
- Gaze handler:
  laravel_backend/app/Http/Controllers/Functions/GazeFunctionsController.php
- Proctor handler:
  laravel_backend/app/Http/Controllers/Functions/ProctorFunctionsController.php
- Function handlers for questions, answers, submissions, and uploads:
  laravel_backend/app/Http/Controllers/Functions/ExamFunctionsController.php
- API token checks:
  laravel_backend/app/Http/Middleware/AuthenticateApiToken.php
- Flutter asset manifest:
  larabel/flutter_student_laravel_client/pubspec.yaml
- Inference service setup:
  laravel_backend/inference_service/README.md

The access token is sensitive. Do not print it in logs, commit it, or send it
to an unrelated service. Use HTTPS for deployed API traffic.
