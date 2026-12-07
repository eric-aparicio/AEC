<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * AuditLog - APPEND ONLY. Never update or delete records.
 * Immutability is enforced at the model level by overriding
 * save() and delete() to throw exceptions if called on existing records.
 * Hash chain links each record to its predecessor for tamper detection.
 */
class AuditLog extends Model
{
    use HasTenancy;

    // No updated_at column - immutable
    public $timestamps = false;

    protected $fillable = [
        'tenant_id', 'entity_type', 'entity_id', 'action',
        'actor_id', 'actor_ip', 'actor_user_agent',
        'old_value', 'new_value', 'hash', 'created_at',
    ];

    protected $casts = [
        'old_value'  => 'array',
        'new_value'  => 'array',
        'created_at' => 'datetime',
    ];

    // Audit log uses bigIncrements, not UUID, for deterministic ordering
    public $incrementing = true;
    protected $keyType = 'integer';
    protected $primaryKey = 'id';

    // -----------------------------------------------------------------------
    // Immutability enforcement
    // -----------------------------------------------------------------------

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new \RuntimeException('AuditLog records are immutable and cannot be updated.');
        }

        if (! $this->created_at) {
            $this->created_at = now()->startOfSecond();
        }

        return parent::save($options);
    }

    public function delete(): bool|null
    {
        throw new \RuntimeException('AuditLog records cannot be deleted. This is a compliance requirement.');
    }

    public function update(array $attributes = [], array $options = []): bool
    {
        throw new \RuntimeException('AuditLog records are immutable and cannot be updated.');
    }

    // -----------------------------------------------------------------------
    // Hash Chain
    // -----------------------------------------------------------------------

    /**
     * Compute the SHA-256 hash for a new record, chaining it to the previous one.
     */
    public static function computeHash(
        ?string $previousHash,
        string  $entityId,
        string  $action,
        ?string $actorId,
        string  $createdAt,
        ?array  $oldValue,
        ?array  $newValue,
        bool    $canonical = true
    ): string {
        $previousHash = $previousHash ?? hash('sha256', 'GENESIS');
        $encode = $canonical ? [static::class, 'canonicalJson'] : 'json_encode';
        $payload = implode('|', [
            $previousHash,
            $entityId,
            $action,
            $actorId ?? 'system',
            $createdAt,
            $encode($oldValue),
            $encode($newValue),
        ]);
        return hash('sha256', $payload);
    }

    /**
     * JSON with object keys sorted recursively. Databases do not preserve
     * key order (MySQL's JSON type reorders keys), so the hash must not
     * depend on it.
     */
    public static function canonicalJson(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort) {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            if (! array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return $v;
        };

        return json_encode($sort($value));
    }

    /**
     * Get the hash of the last audit log entry for chain continuity.
     */
    public static function getLastHash(?string $tenantId = null): ?string
    {
        $query = static::withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
                       ->orderBy('id', 'desc');

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        return $query->value('hash');
    }

    // -----------------------------------------------------------------------
    // Factory method - the ONLY way to create audit log entries
    // -----------------------------------------------------------------------

    public static function record(
        string  $tenantId,
        string  $entityType,
        string  $entityId,
        string  $action,
        ?string $actorId    = null,
        ?array  $oldValue   = null,
        ?array  $newValue   = null,
        ?string $actorIp    = null,
        ?string $userAgent  = null
    ): self {
        // The DB column has second precision: hash exactly what is stored,
        // otherwise verifyChain() can never reproduce the hash.
        $now          = now()->startOfSecond();
        $createdAt    = $now->toISOString();
        $previousHash = static::getLastHash($tenantId);

        $hash = static::computeHash(
            $previousHash,
            $entityId,
            $action,
            $actorId,
            $createdAt,
            $oldValue,
            $newValue
        );

        $log = new static([
            'tenant_id'        => $tenantId,
            'entity_type'      => $entityType,
            'entity_id'        => $entityId,
            'action'           => $action,
            'actor_id'         => $actorId,
            'actor_ip'         => $actorIp ?? request()->ip(),
            'actor_user_agent' => $userAgent ?? request()->userAgent(),
            'old_value'        => $oldValue,
            'new_value'        => $newValue,
            'hash'             => $hash,
            'created_at'       => $now,
        ]);

        $log->save();

        return $log;
    }

    // -----------------------------------------------------------------------
    // Relationships
    // -----------------------------------------------------------------------

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id')
                    ->withoutGlobalScope(\App\Models\Scopes\TenantScope::class);
    }

    // -----------------------------------------------------------------------
    // Verification
    // -----------------------------------------------------------------------

    /**
     * Verify the hash chain integrity for a tenant.
     * Returns true if intact, false if tampering detected.
     */
    public static function verifyChain(string $tenantId): array
    {
        $logs = static::withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
                      ->where('tenant_id', $tenantId)
                      ->orderBy('id', 'asc')
                      ->get();

        $previousHash = hash('sha256', 'GENESIS');
        $corrupted    = [];

        foreach ($logs as $log) {
            $args = [
                $previousHash,
                $log->entity_id,
                $log->action,
                $log->actor_id,
                $log->created_at->toISOString(),
                $log->old_value,
                $log->new_value,
            ];

            // Entries written before canonical encoding use plain json_encode
            if (static::computeHash(...$args) !== $log->hash
                && static::computeHash(...[...$args, false]) !== $log->hash) {
                $corrupted[] = $log->id;
            }

            $previousHash = $log->hash;
        }

        return [
            'intact'    => empty($corrupted),
            'corrupted' => $corrupted,
            'total'     => $logs->count(),
        ];
    }
}
