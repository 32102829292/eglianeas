<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureClientNotDisconnected
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isClient()) {
            return $next($request);
        }

        $clientModel = config('disconnection.client_model');

        if (! is_string($clientModel) || ! class_exists($clientModel) || ! $user instanceof $clientModel) {
            abort(403, 'Client account could not be verified.');
        }

        $query = $clientModel::query();

        if ($column = config('disconnection.role_column')) {
            $query->where($column, config('disconnection.role_value'));
        }

        $client = $query->find($user->getKey());

        if ($client === null || ! method_exists($client, 'activeDisconnection')) {
            abort(403, 'Client account could not be verified.');
        }

        if ($client->activeDisconnection() !== null) {
            abort(403, 'This client account is disconnected.');
        }

        return $next($request);
    }
}
