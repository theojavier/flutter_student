# Flutter Student Laravel API

This is a Laravel 13 / PHP 8.3+ backend using MySQL. The student app now uses it for notifications; Firebase remains in use for other features that have not yet been migrated.

## What this provides

- `POST /api/functions/{functionName}` routes for the callable functions in `admin_project/functions/index.js`.
- MySQL-backed document storage that keeps Firestore-style paths and JSON document data while the client is migrated.
- A separate accounts table and hashed, expiring bearer tokens; Firebase passwords and Firebase custom tokens are not reused.
- Exam-question, answer, review, gaze-calibration, proctoring, heartbeat, monitoring, image, and upload handlers.
- Artisan equivalents for scheduled work: monthly exam status normalization, per-minute inactive-student cleanup, and daily cheating-stat recalculation.
- A flat JSON import command for document data.

Some Firebase behavior has no equivalent in an API-only Laravel service. `getExamCustomToken` returns the current Laravel bearer token with `authType: "bearer"`; this token cannot be passed to Firebase SDK sign-in. Realtime Database listeners and other direct Firestore reads/writes in the Flutter app still need migration before this API can replace Firebase end-to-end.

## Local setup (Windows)

1. Enable PHP extensions `openssl`, `mbstring`, `pdo_mysql`, `pdo_sqlite`, `sqlite3`, `fileinfo`, `curl`, and `zip` in the `php.ini` used by the CLI. Check the active config with `php --ini`; if it reports no config file, create `php.ini` next to the active `php.exe` and set `extension_dir` to that PHP install's `ext` directory.
2. Create a MySQL database named `flutter_student`.
3. Edit the generated `.env` (copy `.env.example` only if `.env` is missing); set `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`.
4. Generate `EXAM_KEY_HEX` as a 64-character hexadecimal key. To read existing encrypted Firebase exam answers, set this to the same secret used by the old `EXAM_KEY`; keep it only in `.env` or your deployment secret store.
5. From this folder, run:

   ```powershell
   composer install
   php artisan key:generate # only if APP_KEY is empty
   php artisan migrate
   php artisan app:create-admin
   php artisan serve
   ```

6. To run scheduled tasks locally, keep `php artisan schedule:work` running in a second terminal.

Set `CORS_ALLOWED_ORIGINS` to the exact web origins used by your Flutter/admin clients before deployment. Do not deploy with `APP_DEBUG=true`.

The CLI must load the enabled extensions for `php artisan` and Composer commands. If running tests with `php artisan test`, `pdo_sqlite` must also be enabled because PHPUnit uses an in-memory SQLite database.

## API usage

Callable-style JSON is accepted as `{"data": {...}}`. Login endpoints are public:

```http
POST /api/functions/loginWithStudentId
Content-Type: application/json

{"data":{"studentId":"S-100","password":"..."}}
```

The response contains `accessToken`. Send it as `Authorization: Bearer <accessToken>` to authenticated endpoints. The returned token is not compatible with Firebase SDK sign-in; clients must be updated to call the Laravel API.

The Flutter student app obtains this API token during sign-in and uses it for notifications. Configure the API URL at build/run time, for example:

```powershell
flutter run -d chrome --dart-define=LARAVEL_API_BASE_URL=http://127.0.0.1:8000
```

For Flutter Web, set `CORS_ALLOWED_ORIGINS` in Laravel's `.env` to the exact origin serving the app (including its port), then clear cached config with `php artisan config:clear`. Notification lists refresh every 45 seconds; they are generated from currently approved exams assigned to the signed-in student.

The Flutter login requires a matching Laravel account and password. Firebase sign-in is retained for app features that still use Firebase, and the Firebase and Laravel user IDs must match.

Other callable-style endpoints use their existing function names, for example:

- `/api/functions/saveGazeCalibration`
- `/api/functions/getGazeCalibration`
- `/api/functions/getExamQuestion`
- `/api/functions/submitExam`
- `/api/functions/reviewExam`
- `/api/functions/registerExamStrike`
- `/api/functions/recordExamHeartbeat`

Exam session operations needed by the web exam client are available at:

- `POST /api/exams/{examId}/start`
- `POST /api/exams/{examId}/answers`
- `POST /api/exams/{examId}/advance`

Upload URLs returned by the upload functions require the same bearer token for `PUT`/`POST` upload and `GET` download. Files are stored on Laravel's local disk; configure a private production storage disk before deployment.

The local Storage backup was copied to `storage/app/private` with its object paths preserved. Profile images are served by `GET /api/media/profile-images/{uid}` only to the owner, an admin, or a teacher assigned to that student; the request must include a Laravel bearer token. Face-verification images use `GET` and `POST /api/face-reference`, are private to the authenticated account, accept JPEGs up to 2 MiB, and cannot be replaced after creation. Exam video and snapshot files remain on the private disk and retain their existing owner-only download checks. No file contents are stored in MySQL.

The Firebase bucket is unchanged. The existing Flutter applications still use Firebase Storage until they are explicitly migrated to these authenticated Laravel endpoints; image requests must send the bearer token, so a plain unauthenticated image URL will not work.

## Firestore data migration

The Google Cloud managed Firestore export in Cloud Storage is a backup, not JSON that this importer can read. Keep that export for recovery. To create MySQL import files, use the separate read-only Admin SDK exporter. It authenticates with Google Application Default Credentials (ADC), recursively reads the current Firestore database and subcollections, and writes bounded JSON chunks; it does not change `admin_project/functions/index.js`. This is a new read of live Firestore, not a conversion of the Cloud Storage backup, and Firestore reads may incur charges.

From `laravel_backend`, install the exporter dependency and run it:

```powershell
Set-Location C:\Users\acer\OneDrive\Desktop\theo\new\flutter_student\laravel_backend\migration_tools
npm install
Set-Location ..
node .\migration_tools\export-firestore.mjs --project rd-final --output C:\firebase-migration\rd-final-export
```

Run `gcloud auth application-default login` first, using an account with permission to read the Firestore database. The exporter only reads Firestore; reads may incur Firestore charges. It excludes Firebase Authentication accounts, Cloud Storage objects, and Realtime Database data.

Firebase Authentication is separate. To export account metadata for the password-migration step, use:

```powershell
node .\migration_tools\export-auth-users.mjs --project rd-final --output C:\firebase-migration\auth-users.json
```

This read-only export omits Firebase password hashes. Keep the output file private and outside the repository. The account import flow must assign unique temporary passwords and require users to change them; do not reuse Firebase passwords or share a common temporary password.

After deploying the new account-state migration, import eligible accounts with unique temporary passwords:

```powershell
php artisan migrate
php artisan auth:import-firebase-users C:\firebase-migration\auth-users.json C:\firebase-migration\temporary-passwords.csv
```

The importer matches Firebase UIDs to `users/{uid}` documents already imported into MySQL. It skips disabled accounts, accounts without a matching profile, and UID/email conflicts; review the summary before distributing credentials. The CSV is sensitive and is written outside the Laravel project. Deliver each password privately and delete the CSV after distribution. Imported users must call `POST /api/functions/changeOwnPassword` with their temporary and new passwords before accessing other authenticated API endpoints.

Import the resulting chunk directory into the configured MySQL database:

```powershell
php artisan firestore:import-json C:\firebase-migration\rd-final-export
```

The importer accepts either one JSON file or a directory of JSON chunks. Each chunk is a JSON object keyed by full Firestore document path, for example:

```json
{"users/firebase-uid-1":{"UID":"firebase-uid-1","role":"student","studentId":"S-100","email":"student@example.test"}}
```

Documents are upserted; importing does not delete MySQL documents that are absent from the source. Keep the Firebase project unchanged until counts and sample documents are verified. The importer converts Firestore timestamp objects (`seconds`/`nanoseconds`) to ISO timestamps. Firebase Auth password hashes and Storage objects are not included; create Laravel credentials for migrated users and migrate Storage files separately.

Create the first Laravel admin with `php artisan app:create-admin`. Users imported from Firebase need new Laravel credentials/tokens; an admin can create replacement accounts with `createUserWithRole`. Migrate Storage files separately and update their URLs.

## Validation

Run the focused backend tests with:

```powershell
php artisan test
```
