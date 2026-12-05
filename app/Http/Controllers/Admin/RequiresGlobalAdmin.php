<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Guards the model provider screens: only global admins may open them.
 */
trait RequiresGlobalAdmin
{
    /**
     * Refuse the request unless it comes from a global admin.
     *
     * @throws AuthorizationException
     */
    private function authorizeGlobalAdmin(Request $request): void
    {
        if (! $request->user()->is_global_admin) {
            throw new AuthorizationException('Only global admins may manage model providers.');
        }
    }
}
