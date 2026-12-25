<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Page filters are single values. A list such as ?search[]=x is ignored instead of crashing the page. */
class DropListQueryValues
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            foreach ($request->query->all() as $key => $value) {
                if (is_array($value)) {
                    $request->query->remove($key);
                }
            }
        }

        return $next($request);
    }
}
