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

        // Certaines routes acceptent un jeton volontairement etroit, qui ne doit
        // RIEN pouvoir faire d'autre. L'application de bureau en embarque un pour
        // le bouton « Envoyer au serveur » : comme il voyage dans l'executable
        // distribue, lui donner l'ability large 'write' reviendrait a diffuser un
        // droit d'ecriture sur toute l'API.
        $scoped = self::scopedAbility($request);

        if ($scoped !== null && $token->can($scoped)) {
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

    /**
     * L'ability etroite qui suffit a cette requete precise, s'il en existe une.
     *
     * Volontairement limite au depot d'une base : un jeton 'backups:upload' est
     * refuse partout ailleurs, y compris sur la liste et le telechargement des
     * bases deja deposees (qui restent des lectures exigeant 'read').
     */
    private static function scopedAbility(Request $request): ?string
    {
        if ($request->isMethod('POST') && $request->is('api/v1/backups')) {
            return 'backups:upload';
        }

        // Le bouton « Envoyer mes donnees » : le poste DEPOSE tout ce qu'il a et
        // ne lit rien. L'ability reste donc etroite — un jeton 'sync:push' est
        // refuse sur toutes les autres routes, y compris les lectures, ce qui
        // evite qu'un jeton extrait de l'executable donne acces aux donnees.
        if ($request->isMethod('POST') && $request->is('api/v1/sync/push')) {
            return 'sync:push';
        }

        // Le pendant en lecture : ce que le poste doit rapatrier pour se mettre a
        // jour. Etroit lui aussi — un jeton 'sync:pull' ne peut RIEN ecrire, et ne
        // lit que ce bundle, pas les bases deposees par les autres postes.
        if ($request->isMethod('GET') && $request->is('api/v1/sync/pull')) {
            return 'sync:pull';
        }

        // « Verifier la synchronisation » : strictement moins que le pull (des
        // identifiants, des horodatages, des comptes -- aucun contenu), donc la
        // meme ability de lecture suffit et aucune n'est ajoutee.
        if ($request->isMethod('GET') && $request->is('api/v1/sync/inventory')) {
            return 'sync:pull';
        }

        return null;
    }
}
