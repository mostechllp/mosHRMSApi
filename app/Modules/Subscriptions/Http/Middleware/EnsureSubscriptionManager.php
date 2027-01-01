<?php

namespace App\Modules\Subscriptions\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubscriptionManager
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');

        if ($user?->status !== 'active' || !in_array($user->role?->name, config('subscriptions.roles'), true)) {
            return response()->json(['status' => 'error', 'message' => 'Forbidden - Access denied'], 403);
        }

        return $next($request);
    }
}
