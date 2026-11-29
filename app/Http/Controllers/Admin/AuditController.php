<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    public function index(Request $request)
    {
        $q = AuditLog::query()->orderByDesc('id');
        $filters = [
            'username' => trim((string) $request->query('username', '')),
            'categorie' => (string) $request->query('categorie', ''),
            'from' => (string) $request->query('from', ''),
            'to' => (string) $request->query('to', ''),
            'q' => trim((string) $request->query('q', '')),
        ];
        if ($filters['username'] !== '') {
            $q->whereRaw('LOWER(username) = ?', [mb_strtolower($filters['username'])]);
        }
        if ($filters['categorie'] !== '') {
            $q->where('entity_type', $filters['categorie']);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['from'])) {
            $q->where('created_at', '>=', $filters['from'] . ' 00:00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['to'])) {
            $q->where('created_at', '<=', $filters['to'] . ' 23:59:59');
        }
        if ($filters['q'] !== '') {
            $like = '%' . mb_strtolower($filters['q']) . '%';
            $q->where(fn ($w) => $w->whereRaw('LOWER(summary) LIKE ?', [$like])->orWhereRaw('LOWER(user_nom) LIKE ?', [$like])->orWhereRaw('LOWER(action) LIKE ?', [$like]));
        }
        $logs = $q->paginate(100)->withQueryString();
        return view('admin.audit', compact('logs', 'filters'));
    }
}
