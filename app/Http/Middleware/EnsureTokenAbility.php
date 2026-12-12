<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureTokenAbility
{
    /**
     * Enforce Sanctum personal access token abilities for a module scope.
     * Read HTTP methods require "<scope>:read" or "<scope>:write" (or "*").
     * Mutating HTTP methods require "<scope>:write" (or "*").
     */
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $token = $user->currentAccessToken();
        if (!$token || $token instanceof TransientToken) {
            return $next($request);
        }

        $isReadMethod = in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true);
        $allowed = $isReadMethod
            ? ($user->tokenCan("{$scope}:read") || $user->tokenCan("{$scope}:write"))
            : $user->tokenCan("{$scope}:write");

        if (!$allowed) {
            $required = $isReadMethod ? "{$scope}:read" : "{$scope}:write";

            return response()->json([
                'success' => false,
                'message' => "Forbidden. Token lacks required ability ({$required}).",
            ], 403);
        }

        return $next($request);
    }
}
