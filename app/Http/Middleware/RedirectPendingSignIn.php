<?php

namespace App\Http\Middleware;

use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a visitor who passed the password step on the remaining sign-in step: forced factor setup
 * while a global admin has no confirmed factor, otherwise the second step.
 */
class RedirectPendingSignIn
{
    /**
     * Routes a visitor pending factor setup may still reach.
     *
     * @var list<string>
     */
    private const array SETUP_ROUTES = ['login.setup'];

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
     * Redirect to factor setup while it is pending, and let every other request through.
     *
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->pendingSecondStep->user();

        if (
            $user !== null
            && $this->pendingSecondStep->setupRequired()
            && ! $this->factors->hasConfirmed($user)
            && ! $request->routeIs(...self::SETUP_ROUTES)
        ) {
            return redirect()->route('login.setup');
        }

        return $next($request);
    }
}
