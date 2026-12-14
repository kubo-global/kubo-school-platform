<?php

namespace App\Models;

/**
 * One applied operation: what it was, the effect that was previewed and applied
 * (with its digest), and who applied it. Written by App\Operations, never edited.
 */
class OperationReceipt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['operation', 'digest', 'effect', 'actor', 'approval', 'agent'];

    protected $casts = [
        'effect' => 'array',
    ];
}
