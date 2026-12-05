<?php

namespace App\Http\Controllers\Api;

use App\Services\SecurityService;
use App\Support\EnvLoader;
use Illuminate\Http\Request;

trait AdminGuard
{
    protected function isAuthorizedAdmin(Request $request, SecurityService $security): bool
    {
        $session = $security->getSessionFromRequest($request);
        if ($session && ($session['role'] ?? '') === 'ADMIN') {
            return true;
        }

        $adminKey = (string) $request->header('x-admin-key', '');
        $expectedKey = (string) (EnvLoader::getEnv('ADMIN_SECRET_KEY') ?? '');
        if ($adminKey !== '' && $expectedKey !== '' && hash_equals($expectedKey, $adminKey)) {
            return true;
        }

        return false;
    }
}
