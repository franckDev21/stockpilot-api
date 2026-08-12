<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Maps the HTTP verb of a request onto the Sanctum ability its token must hold:
 * GET/HEAD/OPTIONS need `read`, everything else needs `write`.
 *
 * Without this, Sanctum abilities are purely decorative — nothing in the app
 * calls tokenCan(), so a token minted with ['read'] could still POST and DELETE.
 * That matters because read-only integrations (the Feujio IA assistant, which
 * only ever issues GETs) hold long-lived tokens.
 *
 * Tokens created by AuthController::login carry ['*'], which satisfies every
 * ability, so the app's own front-end is unaffected.
 *
 * MUST be registered *after* auth:sanctum — it reads the authenticated token,
 * so running it first would let every request through unchecked.
 */
class EnforceTokenAbilities
{
    private const READ_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        // Session-authenticated requests carry a TransientToken, whose can()
        // always returns true — the check below is a no-op for them.
        if ($token === null) {
            return $next($request);
        }

        $required = in_array($request->method(), self::READ_METHODS, true) ? 'read' : 'write';

        if (! $token->can($required)) {
            return response()->json([
                'error' => "This token lacks the '{$required}' ability required for {$request->method()} requests.",
            ], 403);
        }

        return $next($request);
    }
}
