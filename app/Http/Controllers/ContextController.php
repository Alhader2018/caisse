<?php

namespace App\Http\Controllers;

use App\Models\TeteDePont;
use Illuminate\Http\Request;

class ContextController extends Controller
{
    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'tdp_id'  => ['nullable', 'integer'],
            'journee' => ['nullable', 'date_format:Y-m-d'],
        ]);

        if (!$user->isScoped() && !empty($data['tdp_id']) && TeteDePont::whereKey($data['tdp_id'])->exists()) {
            session(['ctx_tdp_id' => (int) $data['tdp_id']]);
        }
        if (!$user->isAgent() && !empty($data['journee'])) {
            session(['ctx_journee' => $data['journee']]);
        }
        return back();
    }
}
