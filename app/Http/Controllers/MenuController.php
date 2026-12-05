<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

/**
 * The plain More page: every navigation item that is not a phone tab, for browsers without JavaScript.
 */
class MenuController extends Controller
{
    /**
     * Render the items of every group the user may see, plus Sign out.
     */
    public function show(): View
    {
        return view('menu');
    }
}
