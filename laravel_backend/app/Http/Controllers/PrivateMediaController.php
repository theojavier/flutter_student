<?php

namespace App\Http\Controllers;

use App\Services\DocumentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class PrivateMediaController extends Controller
{
    public function __construct(private DocumentStore $documents) {}

    public function profileImage(Request $request, string $uid): Response
    {
        $viewerUid = $this->authenticatedUid($request);
        $profile = $this->documents->get("users/{$uid}");
        if (! $profile || ! $this->mayViewProfile($viewerUid, $uid, $profile)) {
            abort(404, 'Profile image not found.');
        }

        $fallbackId = $profile['studentId'] ?? $profile['ID'] ?? $profile['teacherId'] ?? null;
        $path = $this->profileImagePath($profile['profileImage'] ?? null, $fallbackId);
        if (! $path || ! Storage::disk('local')->exists($path)) {
            abort(404, 'Profile image not found.');
        }

        $mimeType = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => abort(404, 'Profile image not found.'),
        };
        $stream = Storage::disk('local')->readStream($path);
        if (! is_resource($stream)) {
            abort(500, 'The profile image could not be read.');
        }

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="'.basename($path).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function getFaceReference(Request $request): JsonResponse
    {
        $uid = $this->authenticatedUid($request);
        $path = $this->faceReferencePath($uid);
        if (! Storage::disk('local')->exists($path)) {
            return response()->json(['exists' => false]);
        }

        $bytes = Storage::disk('local')->get($path);
        if (! is_string($bytes)) {
            abort(500, 'The face reference could not be read.');
        }

        return response()->json([
            'exists' => true,
            'jpegBase64' => base64_encode($bytes),
            'createdAt' => date(DATE_ATOM, Storage::disk('local')->lastModified($path)),
        ]);
    }

    public function saveFaceReference(Request $request): JsonResponse
    {
        $uid = $this->authenticatedUid($request);
        $encodedPhoto = $request->input('jpegBase64');
        if (! is_string($encodedPhoto) || $encodedPhoto === '') {
            return response()->json(['error' => 'The face photo is missing.'], 422);
        }
        if (strlen($encodedPhoto) > (int) ceil(2 * 1024 * 1024 * 4 / 3) + 4) {
            return response()->json(['error' => 'The face photo exceeds the size limit.'], 413);
        }

        $photoBytes = base64_decode($encodedPhoto, true);
        if ($photoBytes === false || strlen($photoBytes) < 3
            || strlen($photoBytes) > 2 * 1024 * 1024
            || substr($photoBytes, 0, 3) !== "\xFF\xD8\xFF") {
            return response()->json(['error' => 'The face photo must be a valid JPEG under 2 MiB.'], 422);
        }

        $path = $this->faceReferencePath($uid);
        if (Storage::disk('local')->exists($path)) {
            return response()->json(['error' => 'A face reference already exists and cannot be replaced.'], 409);
        }
        if (! Storage::disk('local')->put($path, $photoBytes)) {
            abort(500, 'The face reference could not be saved.');
        }

        return response()->json([
            'success' => true,
            'createdAt' => date(DATE_ATOM, Storage::disk('local')->lastModified($path)),
        ], 201);
    }

    private function authenticatedUid(Request $request): string
    {
        $uid = $request->attributes->get('authUid');
        if (! is_string($uid) || $uid === '') {
            abort(401, 'Login required.');
        }

        return $uid;
    }

    private function mayViewProfile(string $viewerUid, string $targetUid, array $targetProfile): bool
    {
        if ($viewerUid === $targetUid) {
            return true;
        }

        $viewer = $this->documents->get("users/{$viewerUid}");
        if (strtolower((string) ($viewer['role'] ?? '')) === 'admin') {
            return true;
        }
        if (strtolower((string) ($viewer['role'] ?? '')) !== 'teacher'
            || strtolower((string) ($targetProfile['role'] ?? '')) !== 'student') {
            return false;
        }

        $studentClassIds = array_map(
            'strval',
            is_array($targetProfile['classIds'] ?? null) ? $targetProfile['classIds'] : [],
        );
        $studentClassId = (string) ($targetProfile['classId'] ?? '');
        foreach ($this->documents->query('classes', fn (array $class): bool => (string) ($class['adviserId'] ?? '') === $viewerUid
            && ! in_array(strtolower((string) ($class['status'] ?? '')), ['archived', 'inactive'], true)
        ) as $classId => $class) {
            $classIds = [(string) $classId, (string) ($class['classId'] ?? '')];
            if (array_intersect($classIds, $studentClassIds) !== []
                || in_array($studentClassId, $classIds, true)) {
                return true;
            }
        }

        return false;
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

    private function faceReferencePath(string $uid): string
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,128}$/', $uid)) {
            abort(422, 'Invalid user ID.');
        }

        return "face-references/{$uid}/reference.jpg";
    }
}
