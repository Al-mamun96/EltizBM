<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiConversationMemory extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'text' => 'encrypted',
            'slots' => 'encrypted:array',
            'human_correction' => 'encrypted',
            'match_score' => 'float',
        ];
    }

    public static function log(array $attributes): ?self
    {
        if (empty($attributes['sender_hash'])) {
            return null;
        }

        return static::create($attributes);
    }
}
