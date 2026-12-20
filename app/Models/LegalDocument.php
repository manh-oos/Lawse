<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class LegalDocument extends Model
{
    use HasFactory;

    /**
     * The supported Pakistani legal jurisdictions.
     *
     * @var list<string>
     */
    public const JURISDICTIONS = [
        'federal',
        'punjab',
        'sindh',
        'kpk',
        'balochistan',
        'ict',
        'ajk',
        'gilgit_baltistan',
    ];

    /**
     * The legal document types used by the platform.
     *
     * @var list<string>
     */
    public const DOCUMENT_TYPES = [
        'act',
        'law',
        'judgment',
        'regulation',
        'order',
        'gazette',
        'by_law',
        'other',
    ];

    /**
     * The verification states a document can be in.
     *
     * @var list<string>
     */
    public const VERIFICATION_STATUSES = [
        'unverified',
        'verified',
        'outdated',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'title',
        'document_type',
        'jurisdiction',
        'issuing_authority',
        'source_url',
        'file_path',
        'version_date',
        'verified_at',
        'verification_status',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'version_date' => 'date:Y-m-d',
        'verified_at' => 'datetime',
    ];

    /**
     * Get the document's legal chunks.
     */
    public function chunks(): HasMany
    {
        return $this->hasMany(LegalChunk::class);
    }

    /**
     * The document's citations, through its chunks.
     */
    public function citations(): HasManyThrough
    {
        return $this->hasManyThrough(MessageCitation::class, LegalChunk::class);
    }

    /**
     * Scope a query to a supported jurisdiction.
     */
    public function scopeInJurisdiction(Builder $query, string $jurisdiction): Builder
    {
        return $query->where('jurisdiction', $jurisdiction);
    }

    /**
     * Scope a query to verified documents only.
     */
    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('verification_status', self::VERIFICATION_STATUSES[1]);
    }

    /**
     * Whether the given jurisdiction is one of the supported ones.
     */
    public static function isJurisdiction(string $jurisdiction): bool
    {
        return in_array($jurisdiction, self::JURISDICTIONS, true);
    }
}
