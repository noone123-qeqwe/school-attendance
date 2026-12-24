<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks administrators for their password again before an action that could
 * hand over or destroy the whole system. One confirmation covers all of these
 * actions for a few minutes.
 */
class RequireAdminPassword extends RequireBiometricPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        return $this->isNeeded($request) ? parent::handle($request, $next) : $next($request);
    }

    private function isNeeded(Request $request): bool
    {
        // These two routes also serve everyday work.
        if ($request->routeIs('admin.user.reset_password')) {
            $target = $request->route('user');

            return !$target instanceof User || $target->isAdmin();
        }

        if ($request->routeIs('admin.settings.update')) {
            return $request->has('admin_ip_whitelist') && $this->changesIpList($request->input('admin_ip_whitelist'));
        }

        return true;
    }

    private function changesIpList(mixed $submitted): bool
    {
        if ($submitted !== null && !is_string($submitted)) {
            return true;
        }

        return EnsureAdminIpWhitelisted::parseEntries($submitted)
            !== EnsureAdminIpWhitelisted::parseEntries((string) Setting::get('admin_ip_whitelist', ''));
    }
}
