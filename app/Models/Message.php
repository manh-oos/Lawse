<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Message extends Model
{
    use HasFactory;

    /**
     * The message roles.
     *
     * @var list<string>
     */
    public const ROLES = ['user', 'assistant'];

    /**
     * The answer statuses an assistant message can carry.
     *
     * @var list<string>
     */
    public const ANSWER_STATUSES = [
        'no_evidence',
        'evidence_found',
        'unverified',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'conversation_id',
        'role',
        'content',
        'answer_status',
        'follow_ups',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'follow_ups' => 'array',
    ];

    /**
     * The conversation this message belongs to.
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * The citations attached to this message.
     */
    public function citations(): HasMany
    {
        return $this->hasMany(MessageCitation::class);
    }

    /**
     * Scope a query to a single role.
     */
    public function scopeFromRole(Builder $query, string $role): Builder
    {
        return $query->where('role', $role);
    }
}
