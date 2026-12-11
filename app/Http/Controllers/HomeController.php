<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    /** Staff dan HOD / supervisor (yang mengisi checklist tiap hari) ke Checklist hari ini; HR / GM / Administrator ke dashboard. */
    public function __invoke(Request $request): RedirectResponse
    {
        return match ($request->user()->role) {
            Role::Staff, Role::Hod => redirect()->route('checklists.today'),
            default => redirect()->route('dashboard'),
        };
    }
}
