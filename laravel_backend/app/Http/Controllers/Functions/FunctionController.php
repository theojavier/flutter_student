<?php

namespace App\Http\Controllers\Functions;

use App\Http\Controllers\Controller;
use App\Services\DocumentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

abstract class FunctionController extends Controller
{
    public function __construct(protected DocumentStore $documents) {}

    abstract public function invoke(Request $request, string $name, array $data): JsonResponse;

    protected function uid(Request $request): string
    {
        $uid = $request->attributes->get('authUid');
        if (! is_string($uid) || $uid === '') {
            abort(401, 'Login required');
        }

        return $uid;
    }

    protected function user(string $uid): array
    {
        $user = $this->documents->get("users/{$uid}");
        if (! $user) {
            abort(404, 'User record not found');
        }

        return $user;
    }

    protected function requireRole(string $uid, array $roles): array
    {
        $user = $this->user($uid);
        if (! in_array(strtolower((string) ($user['role'] ?? '')), $roles, true)) {
            abort(403, 'You do not have permission to perform this action.');
        }

        return $user;
    }

    protected function document(string $path): array
    {
        return $this->documents->get($path) ?? abort(404, 'Record not found.');
    }

    protected function success(array $data = []): JsonResponse
    {
        return response()->json($data);
    }

    protected function removeToken(string $uid, Request $request): void
    {
        $token = $request->bearerToken();
        if ($token) {
            DB::table('api_tokens')
                ->where('uid', $uid)
                ->where('token_hash', hash('sha256', $token))
                ->delete();
        }
    }
}
