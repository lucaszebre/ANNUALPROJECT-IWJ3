<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Where a member lands after login: teachers and admins on "Mes cours", students on
 * "Mes apprentissages". Both pages already exist, so the dashboard has no page of its own.
 */
class DashboardController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        return redirect()->route(Gate::allows('teach') ? 'teaching' : 'learning');
    }
}
