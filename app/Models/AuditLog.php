<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * Enregistre une action dans le journal d'audit. Ne bloque jamais l'action métier.
     */
    public static function record(
        ?User $user,
        string $action,
        string $entityType,
        string|int $entityId,
        string $summary,
        array $details = [],
        ?int $tdpId = null
    ): void {
        try {
            $req = request();
            static::create([
                'user_id'         => $user?->id,
                'username'        => (string) ($user?->username ?? 'système'),
                'user_nom'        => (string) ($user?->nom ?? ''),
                'user_role'       => (string) ($user?->role ?? 'system'),
                'action'          => mb_substr($action, 0, 64),
                'entity_type'     => mb_substr($entityType, 0, 32),
                'entity_id'       => mb_substr((string) $entityId, 0, 64),
                'tete_de_pont_id' => $tdpId,
                'summary'         => mb_substr($summary, 0, 600),
                'details_json'    => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                'ip_address'      => mb_substr((string) $req?->ip(), 0, 64),
                'user_agent'      => mb_substr((string) $req?->userAgent(), 0, 200),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
