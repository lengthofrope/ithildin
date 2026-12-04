<?php

namespace App\Http\Middleware;

use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a visitor who passed the password step on the remaining sign-in step: forced factor setup
 * while a user who must have a factor has none confirmed, otherwise the second step.
 */
class RedirectPendingSignIn
{
    /**
     * Routes a visitor pending factor setup may still reach.
     *
     * @var list<string>
     */
    private const array SETUP_ROUTES = ['login.setup', 'login.setup.totp', 'login.setup.totp.confirm', 'login.setup.webauthn.options', 'login.setup.webauthn', 'logout'];

    /**
     * Routes a visitor pending the second step may still reach.
     *
     * @var list<string>
     */
    private const array SECOND_STEP_ROUTES = ['login', 'login.store', 'login.verify', 'login.verify.totp', 'login.verify.recovery-code', 'login.verify.webauthn.options', 'login.verify.webauthn', 'logout'];

    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param SecondFactors $factors tells whether the user has confirmed a second factor
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly SecondFactors $factors,
    ) {
    }

    /**
     * Redirect to factor setup or the second step while one is pending, unless the request is for
     * a route that step allows; without a pending step every request passes.
     *
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null) {
            return $next($request);
        }

        if ($this->pendingSecondStep->setupRequired() && ! $this->factors->hasConfirmed($user)) {
            return $request->routeIs(...self::SETUP_ROUTES) ? $next($request) : redirect()->route('login.setup');
        }

        return $request->routeIs(...self::SECOND_STEP_ROUTES) ? $next($request) : redirect()->route('login.verify');
    }
}
