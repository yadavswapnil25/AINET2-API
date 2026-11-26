<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin API routes: the caller must be logged in AND be an admin (role 1).
 *
 * Members get the same kind of token as admins when they log in on the
 * website, so `auth:api` alone is not enough to protect the admin routes.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || (int) $user->role_id !== 1) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized',
                'errors' => ['message' => 'Only admin users can access this resource'],
            ], 403);
        }

        return $next($request);
    }
}
