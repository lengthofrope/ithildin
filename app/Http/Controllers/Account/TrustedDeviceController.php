<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Security\TrustedDevices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Lets a signed-in user revoke their trusted devices under Account › Security.
 */
class TrustedDeviceController extends Controller
{
    /**
     * @param TrustedDevices $trustedDevices revokes the user's trusted devices
     */
    public function __construct(private readonly TrustedDevices $trustedDevices)
    {
    }

    /**
     * Revoke every device the user trusted, so each one needs the second step again.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $this->trustedDevices->revokeAll($request->user());

        return redirect()->back()->with('status', 'trusted-devices-revoked');
    }
}
