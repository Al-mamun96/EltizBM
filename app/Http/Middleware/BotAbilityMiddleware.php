<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class BotAbilityMiddleware
{
    public function handle(Request $request, Closure $next, string $ability)
    {
        $record = $request->attributes->get('bot_automation');
        $abilities = $record->abilities ?? [];
        // Tokens issued before catalog:write existed already carry the
        // trusted orders:write scope; let them set stock counts without
        // forcing the owner to re-issue the token.
        $allowed = in_array($ability, $abilities, true)
            || ($ability === 'catalog:write' && in_array('orders:write', $abilities, true));
        if (! $record || ! $allowed) {
            return response()->json(['error' => ['code' => 'forbidden', 'message' => 'This API token does not allow this action.']], 403);
        }

        return $next($request);
    }
}
