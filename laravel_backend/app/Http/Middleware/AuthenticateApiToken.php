<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $publicFunctions = [
            'loginWithStudentId',
            'loginWithTeacherId',
            'loginWithAdminId',
            'resetPasswordById',
            'resetAdminPasswordById',
        ];
        if (in_array((string) $request->route('name'), $publicFunctions, true)) {
            return $next($request);
        }

        $plainTextToken = $request->bearerToken();
        if (! $plainTextToken) {
            return response()->json(['error' => 'Login required'], 401);
        }

        $token = DB::table('api_tokens')
            ->where('token_hash', hash('sha256', $plainTextToken))
            ->first();

        if (! $token || ($token->expires_at && now()->greaterThan($token->expires_at))) {
            return response()->json(['error' => 'Invalid or expired API token'], 401);
        }

        $account = DB::table('firebase_accounts')->where('uid', $token->uid)->first();
        if (! $account || ! $account->is_active) {
            return response()->json(['error' => 'Invalid or disabled account'], 401);
        }
        if ($account->must_change_password && $request->route('name') !== 'changeOwnPassword') {
            return response()->json([
                'error' => 'Change your temporary password before continuing.',
                'code' => 'password_change_required',
            ], 403);
        }

        $request->attributes->set('authUid', $token->uid);
        $request->attributes->set('authTokenId', $token->id);
        DB::table('api_tokens')->where('id', $token->id)->update(['last_used_at' => now()]);

        return $next($request);
    }
}
