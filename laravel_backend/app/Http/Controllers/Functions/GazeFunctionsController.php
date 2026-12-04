<?php

namespace App\Http\Controllers\Functions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class GazeFunctionsController extends FunctionController
{
    private const VERSION = 4;

    private const MAX_SAMPLES = 200;

    private const MAX_BATCH = 25;

    private const MAX_ROWS = 150;

    private const MAX_INFERENCE_REQUESTS_PER_MINUTE = 2000;

    private const MIN_CALIBRATION_AGE_DAYS = 7;

    private const SAMPLE_KEYS = ['ox', 'oy', 'yaw', 'pitch', 'roll', 'cx', 'cy', 'scale', 'sx', 'sy'];

    public function invoke(Request $request, string $name, array $data): JsonResponse
    {
        return match ($name) {
            'saveGazeCalibration' => $this->save($request, $data),
            'getGazeCalibration' => $this->get($request, $data),
            'addGazeLearning' => $this->addLearning($request, $data),
            'getGazeCalibrationStatus' => $this->status($request),
            'test_model_api_mediapipe_and_yolo' => $this->proxyInference($request, $data),
            default => response()->json(['error' => "Unsupported function: {$name}"], 501),
        };
    }

    private function proxyInference(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $rateLimitKey = "gaze-inference:{$uid}:{$request->ip()}";
        if (RateLimiter::increment($rateLimitKey, 60) > self::MAX_INFERENCE_REQUESTS_PER_MINUTE) {
            return response()->json(['error' => 'Gaze inference request limit exceeded.'], 429);
        }

        $operation = $data['operation'] ?? null;
        if (! is_string($operation) || ! in_array($operation, ['info', 'face_mesh', 'yolo'], true)) {
            return response()->json(['error' => 'Unsupported gaze inference operation.'], 422);
        }

        $payload = ['operation' => $operation];
        if ($operation === 'face_mesh') {
            $image = $data['image'] ?? null;
            $decodedImage = is_string($image) ? base64_decode($image, true) : false;
            if ($decodedImage === false || $decodedImage === '' || strlen($decodedImage) > 1_500_000) {
                return response()->json(['error' => 'A valid camera image of at most 1.5 MB is required.'], 422);
            }
            $payload['image'] = $image;
        } elseif ($operation === 'yolo') {
            $imageGray = $data['imageGray'] ?? null;
            $size = $data['size'] ?? null;
            $decodedTensor = is_string($imageGray) ? base64_decode($imageGray, true) : false;
            if ($size !== 128 || $decodedTensor === false || strlen($decodedTensor) !== 128 * 128) {
                return response()->json(['error' => 'A 128 by 128 grayscale eye tensor is required.'], 422);
            }
            $payload['imageGray'] = $imageGray;
            $payload['size'] = $size;
        }

        $url = trim((string) config('services.gaze_inference.url'));
        $apiKey = trim((string) config('services.gaze_inference.api_key'));
        if ($url === '' || $apiKey === '') {
            return response()->json(['error' => 'Gaze inference service is not configured.'], 503);
        }

        try {
            $serviceResponse = Http::withHeaders(['X-API-Key' => $apiKey])
                ->connectTimeout(3)
                ->timeout(min(60, max(1, (int) config('services.gaze_inference.timeout', 15))))
                ->post(rtrim($url, '/').'/infer', $payload);
        } catch (ConnectionException $exception) {
            report($exception);

            return response()->json(['error' => 'Gaze inference service is unavailable.'], 503);
        }

        $responseData = $serviceResponse->json();
        if (! $serviceResponse->successful() || ! is_array($responseData)) {
            return response()->json(['error' => 'Gaze inference service failed to process the request.'], 502);
        }

        return response()->json($responseData);
    }

    private function save(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $platform = $this->platform($data['platform'] ?? null);
        $calibration = $data['calibrationData'] ?? null;
        $this->validateCalibration($calibration);

        $samples = $data['learningSamples'] ?? $data['learningData'] ?? [];
        if (! is_array($samples) || count($samples) > self::MAX_SAMPLES) {
            return response()->json(['error' => 'Learning samples must be an array of at most 200 items.'], 422);
        }
        $newSamples = [];
        foreach ($samples as $index => $sample) {
            $newSamples[] = $this->normalizeSample($sample, $index);
        }

        $path = "users/{$uid}/gazeCalibration/{$platform}";
        $result = DB::transaction(function () use ($path, $platform, $calibration, $newSamples): array {
            $existing = $this->documents->get($path) ?? [];
            $oldSamples = array_values(array_filter(array_map(
                fn (mixed $sample): ?array => $this->normalizeSampleOrNull($sample),
                is_array($existing['learningSamples'] ?? null) ? $existing['learningSamples'] : [],
            )));
            $merged = $this->recentSamples([...$oldSamples, ...$newSamples]);
            $count = max(0, (int) ($existing['calibrationCount'] ?? 0)) + 1;
            $now = (int) floor(microtime(true) * 1000);
            $accuracy = isset($calibration['accuracy']) ? (float) $calibration['accuracy'] : null;

            $this->documents->set($path, [
                'platform' => $platform,
                'version' => self::VERSION,
                'gazeVersion' => self::VERSION,
                'calibrationData' => $calibration,
                'learningSamples' => $merged,
                'learningSampleCount' => count($merged),
                'accuracy' => $accuracy,
                'calibrationCount' => $count,
                'createdAt' => $existing['createdAt'] ?? $now,
                'calibratedAt' => $now,
                'lastCalibrationAt' => $now,
                'updatedAt' => $now,
                'lastUpdated' => $now,
            ]);

            return ['learningSampleCount' => count($merged), 'calibrationCount' => $count, 'accuracy' => $accuracy];
        });

        return response()->json([
            'success' => true,
            'platform' => $platform,
            'accuracy' => $result['accuracy'],
            'learningSampleCount' => $result['learningSampleCount'],
            'totalSamples' => $result['learningSampleCount'],
            'calibrationCount' => $result['calibrationCount'],
        ]);
    }

    private function get(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $platform = $this->platform($data['platform'] ?? null);
        $record = $this->documents->get("users/{$uid}/gazeCalibration/{$platform}");
        if (! $record) {
            return response()->json([
                'exists' => false,
                'platform' => $platform,
                'calibrationData' => null,
                'learningSamples' => [],
                'learningSampleCount' => 0,
            ]);
        }

        $calibratedAt = $this->timestampMillis(
            $record['calibratedAt'] ?? $record['lastCalibrationAt'] ?? $record['createdAt'] ?? $record['lastUpdated'] ?? null,
        );
        $daysOld = $calibratedAt > 0
            ? max(0, (int) floor(((int) floor(microtime(true) * 1000) - $calibratedAt) / 86_400_000))
            : null;

        return response()->json([
            'exists' => true,
            'platform' => $platform,
            'calibrationData' => $record['calibrationData'] ?? null,
            'learningSamples' => is_array($record['learningSamples'] ?? null) ? $record['learningSamples'] : [],
            'learningSampleCount' => (int) ($record['learningSampleCount'] ?? 0),
            'gazeVersion' => $record['gazeVersion'] ?? $record['version'] ?? self::VERSION,
            'accuracy' => is_numeric($record['accuracy'] ?? null) ? (float) $record['accuracy'] : null,
            'createdAt' => $this->timestampMillis($record['createdAt'] ?? null) ?: null,
            'calibratedAt' => $calibratedAt ?: null,
            'lastUpdated' => $this->timestampMillis($record['updatedAt'] ?? $record['lastUpdated'] ?? null) ?: null,
            'daysOld' => $daysOld,
            'needsRecalibration' => $daysOld !== null && $daysOld > self::MIN_CALIBRATION_AGE_DAYS,
            'calibrationCount' => (int) ($record['calibrationCount'] ?? 1),
        ]);
    }

    private function addLearning(Request $request, array $data): JsonResponse
    {
        $uid = $this->uid($request);
        $platform = $this->platform($data['platform'] ?? null);
        $samples = $data['samples'] ?? null;
        if (! is_array($samples) || count($samples) < 1 || count($samples) > self::MAX_BATCH) {
            return response()->json(['error' => 'Samples must be a non-empty array of at most 25 items.'], 422);
        }
        if (isset($data['examId']) && (! is_string($data['examId']) || strlen($data['examId']) > 128)) {
            return response()->json(['error' => 'examId must be a string of at most 128 characters.'], 422);
        }

        $receivedAt = (int) floor(microtime(true) * 1000);
        $newSamples = [];
        foreach ($samples as $index => $sample) {
            $normalized = $this->normalizeSample($sample, $index);
            $normalized['timestamp'] = $receivedAt;
            $normalized['spot'] = -1;
            $normalized['w'] = 4;
            $normalized['addedAt'] = $receivedAt;
            $normalized['source'] = is_string($sample['source'] ?? null)
                ? substr($sample['source'], 0, 64)
                : 'exam-learning';
            if (! empty($data['examId'])) {
                $normalized['examId'] = $data['examId'];
            }
            $newSamples[] = $normalized;
        }

        $path = "users/{$uid}/gazeCalibration/{$platform}";
        $result = DB::transaction(function () use ($path, $platform, $newSamples): array {
            $record = $this->documents->get($path);
            if (! $record) {
                abort(412, "No {$platform} calibration found. Please calibrate first.");
            }
            $existingSamples = array_values(array_filter(array_map(
                fn (mixed $sample): ?array => $this->normalizeSampleOrNull($sample),
                is_array($record['learningSamples'] ?? null) ? $record['learningSamples'] : [],
            )));
            $merged = $this->recentSamples([...$existingSamples, ...$newSamples]);
            $now = (int) floor(microtime(true) * 1000);
            $this->documents->set($path, [
                'learningSamples' => $merged,
                'learningSampleCount' => count($merged),
                'lastLearningAt' => $now,
                'updatedAt' => $now,
                'lastUpdated' => $now,
            ], true);

            return [
                'added' => count($newSamples),
                'total' => count($merged),
                'dropped' => max(0, count($existingSamples) + count($newSamples) - count($merged)),
            ];
        });

        return response()->json([
            'success' => true,
            'platform' => $platform,
            ...$result,
            'learningSampleCount' => $result['total'],
        ]);
    }

    private function status(Request $request): JsonResponse
    {
        $uid = $this->uid($request);
        $statuses = [];
        foreach (['pc', 'mobile'] as $platform) {
            $record = $this->documents->get("users/{$uid}/gazeCalibration/{$platform}");
            if (! $record) {
                $statuses[$platform] = [
                    'calibrated' => false,
                    'needsRecalibration' => false,
                    'accuracy' => null,
                    'learningSampleCount' => 0,
                    'daysOld' => null,
                    'lastUpdated' => null,
                ];

                continue;
            }
            $calibratedAt = $this->timestampMillis(
                $record['calibratedAt'] ?? $record['lastCalibrationAt'] ?? $record['createdAt'] ?? $record['lastUpdated'] ?? null,
            );
            $daysOld = $calibratedAt > 0
                ? max(0, (int) floor(((int) floor(microtime(true) * 1000) - $calibratedAt) / 86_400_000))
                : null;
            $statuses[$platform] = [
                'calibrated' => ! empty($record['calibrationData']),
                'needsRecalibration' => $daysOld !== null && $daysOld > self::MIN_CALIBRATION_AGE_DAYS,
                'accuracy' => is_numeric($record['accuracy'] ?? null) ? (float) $record['accuracy'] : null,
                'learningSampleCount' => (int) ($record['learningSampleCount'] ?? 0),
                'daysOld' => $daysOld,
                'lastUpdated' => $this->timestampMillis($record['updatedAt'] ?? $record['lastUpdated'] ?? null) ?: null,
                'calibratedAt' => $calibratedAt ?: null,
                'calibrationCount' => (int) ($record['calibrationCount'] ?? 1),
            ];
        }

        return response()->json($statuses);
    }

    private function platform(mixed $value): string
    {
        if (! is_string($value) || ! in_array(strtolower(trim($value)), ['pc', 'mobile'], true)) {
            abort(422, "Platform must be 'pc' or 'mobile'.");
        }

        return strtolower(trim($value));
    }

    private function normalizeSample(mixed $sample, int|string $index): array
    {
        $normalized = $this->normalizeSampleOrNull($sample);
        if (! $normalized) {
            abort(422, "Invalid learning sample at index {$index}; gaze features must be finite and target coordinates must be between 0 and 1.");
        }

        return $normalized;
    }

    private function normalizeSampleOrNull(mixed $sample): ?array
    {
        if (! is_array($sample)) {
            return null;
        }
        $normalized = [];
        foreach (self::SAMPLE_KEYS as $key) {
            if (! isset($sample[$key]) || ! is_numeric($sample[$key]) || ! is_finite((float) $sample[$key])) {
                return null;
            }
            $normalized[$key] = (float) $sample[$key];
        }
        if ($normalized['sx'] < 0 || $normalized['sx'] > 1 || $normalized['sy'] < 0 || $normalized['sy'] > 1) {
            return null;
        }
        foreach (['timestamp', 'addedAt', 'spot', 'w'] as $key) {
            if (isset($sample[$key]) && is_numeric($sample[$key]) && is_finite((float) $sample[$key])) {
                $normalized[$key] = (float) $sample[$key];
            }
        }
        foreach (['source', 'examId'] as $key) {
            if (is_string($sample[$key] ?? null)) {
                $normalized[$key] = substr($sample[$key], 0, 128);
            }
        }
        if (array_key_exists('gate', $sample) && is_bool($sample['gate'])) {
            $normalized['gate'] = $sample['gate'];
        }

        return $normalized;
    }

    private function validateCalibration(mixed $calibration): void
    {
        if (! is_array($calibration)
            || ($calibration['version'] ?? null) !== self::VERSION
            || (array_key_exists('inferenceMode', $calibration)
                && ! in_array($calibration['inferenceMode'], ['api', 'local'], true))
            || ($calibration['geometryOk'] ?? null) !== true
            || ! is_array($calibration['modelQuad'] ?? null)
            || ! is_array($calibration['modelLin'] ?? null)
            || ! is_array($calibration['rows'] ?? null)
            || count($calibration['rows']) < 1
            || count($calibration['rows']) > self::MAX_ROWS
            || (isset($calibration['calibrationHistory'])
                && (! is_array($calibration['calibrationHistory'])
                    || count($calibration['calibrationHistory']) > self::MAX_ROWS))) {
            abort(422, 'Invalid calibration data structure.');
        }
        if (isset($calibration['headBase'])) {
            if (! is_array($calibration['headBase'])) {
                abort(422, 'Calibration headBase must contain finite yaw, pitch, and roll values.');
            }
            foreach (['yaw', 'pitch', 'roll'] as $key) {
                if (! isset($calibration['headBase'][$key])
                    || ! is_numeric($calibration['headBase'][$key])
                    || ! is_finite((float) $calibration['headBase'][$key])) {
                    abort(422, "Calibration headBase value is invalid: {$key}.");
                }
            }
        }
        foreach ([...$calibration['rows'], ...($calibration['calibrationHistory'] ?? [])] as $index => $row) {
            if (! is_array($row)) {
                abort(422, "Invalid calibration row at index {$index}.");
            }
            foreach (self::SAMPLE_KEYS as $key) {
                if (! isset($row[$key]) || ! is_numeric($row[$key]) || ! is_finite((float) $row[$key])) {
                    abort(422, "Invalid calibration row value: {$key}.");
                }
            }
            if ($row['sx'] < 0 || $row['sx'] > 1 || $row['sy'] < 0 || $row['sy'] > 1) {
                abort(422, 'Calibration targets must be between 0 and 1.');
            }
        }
        if (isset($calibration['accuracy'])
            && (! is_numeric($calibration['accuracy']) || ! is_finite((float) $calibration['accuracy']) || $calibration['accuracy'] < 0)) {
            abort(422, 'Calibration accuracy must be a non-negative number.');
        }
        if (strlen(json_encode($calibration, JSON_THROW_ON_ERROR)) > 512 * 1024) {
            abort(422, 'Calibration data is too large.');
        }
    }

    private function recentSamples(array $samples): array
    {
        usort($samples, fn (array $a, array $b): int => (int) ($a['timestamp'] ?? $a['addedAt'] ?? 0)
            <=> (int) ($b['timestamp'] ?? $b['addedAt'] ?? 0));

        return array_slice($samples, -self::MAX_SAMPLES);
    }

    private function timestampMillis(mixed $value): int
    {
        if (is_numeric($value)) {
            return (int) $value;
        }
        if (is_string($value)) {
            $timestamp = strtotime($value);

            return $timestamp === false ? 0 : $timestamp * 1000;
        }

        return 0;
    }
}
