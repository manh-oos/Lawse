<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LegalChunk extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'legal_document_id',
        'external_chunk_id',
        'section_number',
        'heading',
        'content',
        'embedding',
        'vector',
        'vector_model',
        'chunk_index',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'embedding' => 'array',
        'vector'    => 'array',
    ];

    /**
     * The chunk's parent document.
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(LegalDocument::class, 'legal_document_id');
    }

    /**
     * The citations that point at this chunk.
     */
    public function citations(): HasMany
    {
        return $this->hasMany(MessageCitation::class);
    }
}
