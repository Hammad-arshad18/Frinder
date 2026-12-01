<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One nightly training run of the conversation-chemistry model (see App\Services\Chemistry).
 * `active` means it passed its own backtest; only the active model can change the deck.
 */
class ChemistryModel extends Model
{
    protected $fillable = ['params', 'metrics', 'active', 'trained_at'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'metrics' => 'array',
            'active' => 'boolean',
            'trained_at' => 'datetime',
        ];
    }
}
