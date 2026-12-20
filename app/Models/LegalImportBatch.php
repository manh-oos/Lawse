<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Registry of external embedding imports.
 *
 * Each row records one batch (one export file) from the Colab
 * embedding pipeline. The import command is idempotent: re-running
 * it with the same file skips chunks whose vectors already match
 * the expected dimension and model.
 */
class LegalImportBatch extends Model
{
    use HasFactory;

    /**
     * The batch lifecycle states.
     *
     * @var list<string>
     */
    public const STATUSES = [
        'pending',
        'imported',
        'failed',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'source',
        'file_path',
        'total_rows',
        'imported_rows',
        'status',
        'meta',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'total_rows'    => 'int',
        'imported_rows' => 'int',
        'meta'          => 'array',
    ];
}
