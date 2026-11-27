<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRole
{
    public function handle(
        Request $request,
        Closure $next,
        string ...$roles
    ): Response {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Silakan login terlebih dahulu.',
            ], 401);
        }

        if (! collect($roles)->contains(fn ($role) => $user->hasRole($role))) {
            return response()->json([
                'success' => false,
                'message' => 'Kamu tidak memiliki akses.',
            ], 403);
        }

        return $next($request);
    }
}
