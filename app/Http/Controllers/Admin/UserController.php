<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\CaisseException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Commercial;
use App\Models\TeteDePont;
use App\Models\User;
use App\Support\Caisse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $users = User::with(['teteDePont', 'commercial'])->orderBy('role')->orderBy('nom')->get();
        $tdps = TeteDePont::orderBy('nom')->get();
        $commerciaux = Commercial::where('actif', true)->orderBy('nom')->get();
        $editing = $request->filled('edit') ? $users->firstWhere('id', (int) $request->query('edit')) : null;
        return view('admin.users', ['users' => $users, 'tdps' => $tdps, 'editing' => $editing, 'roles' => Caisse::ROLES, 'commerciaux' => $commerciaux]);
    }

    private function validated(Request $request, ?User $user = null): array
    {
        $data = $request->validate([
            'username' => ['required', 'regex:/^[a-z0-9._-]{2,64}$/', Rule::unique('users', 'username')->ignore($user?->id)],
            'nom' => ['required', 'string', 'max:120'],
            'role' => ['required', Rule::in(array_keys(Caisse::ROLES))],
            'tete_de_pont_id' => ['nullable', 'integer', 'exists:tetes_de_pont,id'],
            'commercial_id' => ['nullable', 'integer', 'exists:commerciaux,id'],
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:8'],
        ], [
            'username.regex' => 'Identifiant : 2 à 64 caractères en minuscules (lettres, chiffres, . _ -), sans espace.',
            'username.unique' => 'Cet identifiant est déjà utilisé.',
            'password.required' => 'Mot de passe requis (8 caractères minimum).',
            'password.min' => 'Le mot de passe doit contenir au moins 8 caractères.',
        ]);
        $scoped = in_array($data['role'], ['agent_saisie', 'commercial', 'tete_de_pont'], true);
        if ($scoped && empty($data['tete_de_pont_id'])) {
            throw new CaisseException('Un compte tête de pont, agent de saisie ou commercial doit être affecté à une tête de pont.');
        }
        $out = [
            'username' => strtolower($data['username']),
            'nom' => trim($data['nom']),
            'role' => $data['role'],
            'tete_de_pont_id' => $scoped ? (int) $data['tete_de_pont_id'] : null,
            'commercial_id' => $data['role'] === 'commercial' && !empty($data['commercial_id']) ? (int) $data['commercial_id'] : null,
            'actif' => $request->boolean('actif', true),
        ];
        if (!empty($data['password'])) {
            $out['password'] = $data['password'];
        }
        return $out;
    }

    /**
     * Compte tête de pont : types de PDV (RNS, RS, kiosque) dont sa tête de pont reçoit les opérations.
     * Enregistré sur la tête de pont : la règle vaut pour tous ses comptes (agents et commerciaux compris).
     */
    private function typesPdv(Request $request, array $data): ?array
    {
        if ($data['role'] !== 'tete_de_pont' || !$request->boolean('types_pdv_present')) {
            return null;
        }
        $types = array_values(array_intersect(array_keys(Caisse::TYPES_PDV), (array) $request->input('types_pdv', [])));
        if (!$types) {
            throw new CaisseException('Cochez au moins un type de PDV (RNS, RS ou Kiosque) que la tête de pont reçoit.');
        }
        return $types;
    }

    private function enregistrerTypesPdv(?array $types, User $u, Request $request): void
    {
        $tdp = $types !== null ? $u->teteDePont : null;
        if (!$tdp) {
            return;
        }
        $avant = $tdp->typesPdv();
        // Tous cochés : null (les nouveaux types éventuels seront acceptés aussi)
        $tdp->update(['types_pdv' => count($types) === count(Caisse::TYPES_PDV) ? null : $types]);
        if ($avant !== $tdp->typesPdv()) {
            AuditLog::record($request->user(), 'tdp.types_pdv', 'tete_de_pont', $tdp->id, "Types de PDV reçus par {$tdp->label()} : "
                . implode(', ', array_map(fn ($t) => Caisse::TYPES_PDV[$t], $tdp->typesPdv())), [], $tdp->id);
        }
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $types = $this->typesPdv($request, $data);
        $u = User::create($data);
        $this->enregistrerTypesPdv($types, $u, $request);
        AuditLog::record($request->user(), 'user.create', 'user', $u->id, "Création utilisateur « {$u->username} » ({$u->nom} · {$u->roleLabel()})", [], $u->tete_de_pont_id);
        return redirect()->route('admin.users')->with('success', "Compte « {$u->username} » créé.");
    }

    public function update(Request $request, User $user)
    {
        $data = $this->validated($request, $user);
        $types = $this->typesPdv($request, $data);
        if ($user->id === $request->user()->id && (!$data['actif'] || $data['role'] !== 'admin')) {
            throw new CaisseException('Vous ne pouvez pas désactiver votre propre compte ni retirer votre rôle administrateur.');
        }
        $user->update($data);
        $this->enregistrerTypesPdv($types, $user->fresh('teteDePont'), $request);
        if (!$user->actif || isset($data['password'])) {
            // Déconnecte les sessions ouvertes de ce compte
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        AuditLog::record($request->user(), 'user.update', 'user', $user->id,
            "Modification utilisateur « {$user->username} » ({$user->roleLabel()} · " . ($user->actif ? 'actif' : 'désactivé') . (isset($data['password']) ? ' · mot de passe changé' : '') . ')',
            [], $user->tete_de_pont_id);
        return redirect()->route('admin.users')->with('success', "Compte « {$user->username} » mis à jour.");
    }
}
