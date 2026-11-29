<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function show()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string'],
        ]);
        $username = strtolower(trim($data['username']));

        if (!Auth::attempt(['username' => $username, 'password' => $data['password']], $request->boolean('remember'))) {
            AuditLog::record(null, 'auth.login_failed', 'auth', $username, "Échec de connexion pour « {$username} »");
            return back()->withInput($request->only('username'))->withErrors(['username' => 'Identifiant ou mot de passe incorrect.']);
        }

        /** @var User $user */
        $user = Auth::user();
        if (!$user->actif) {
            Auth::logout();
            return back()->withInput($request->only('username'))->withErrors(['username' => 'Ce compte est désactivé. Contactez un administrateur.']);
        }

        $request->session()->regenerate();
        AuditLog::record($user, 'auth.login', 'auth', $user->id, "Connexion ({$user->nom} · {$user->roleLabel()})", [], $user->tete_de_pont_id);

        return redirect()->intended(route('home'));
    }

    public function logout(Request $request)
    {
        AuditLog::record($request->user(), 'auth.logout', 'auth', (string) $request->user()?->id, 'Déconnexion');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }
}
