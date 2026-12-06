<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController
{
    public function loginForm() { return view('auth-login'); }

    public function login(Request $request)
    {
        $credentials = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        if (!Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'Those credentials did not match our records.'])->onlyInput('email');
        }
        $this->claimLegacyProjects($request, $request->user());
        $request->session()->regenerate();
        return redirect()->intended(route('dashboard'));
    }

    public function registerForm() { return view('auth-register'); }

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
        ]);
        $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => Hash::make($data['password'])]);
        Auth::login($user);
        $this->claimLegacyProjects($request, $user);
        $request->session()->regenerate();
        return redirect()->route('dashboard');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }

    private function claimLegacyProjects(Request $request, User $user): void
    {
        $token = $request->session()->get('owner_token');
        if (is_string($token) && $token !== '') {
            $user->projects()->whereNull('user_id')->where('owner_token', $token)->update(['user_id' => $user->id]);
        }
    }
}
