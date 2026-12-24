<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SignupRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class RegistrationController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Signup');
    }

    public function store(SignupRequest $request): RedirectResponse
    {
        $user = User::create($request->validated());

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect('/');
    }
}
