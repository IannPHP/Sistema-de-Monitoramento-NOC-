<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Libera a rota só para os papéis indicados. Ex.: ->middleware('papel:admin,tecnico')
 */
class Papel
{
    public function handle(Request $request, Closure $next, string ...$papeis)
    {
        $user = $request->user();
        abort_unless($user && $user->active && in_array($user->role, $papeis, true), 403, 'Sem permissão para esta área.');

        return $next($request);
    }
}
