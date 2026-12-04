<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

/**
 * Shows the second step to a user who passed the password step.
 */
class SecondStepController extends Controller
{
    /**
     * Show the second step.
     */
    public function create(): View
    {
        return view('auth.verify');
    }
}
