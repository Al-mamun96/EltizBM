<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiKnowledgeSheet extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'active' => 'boolean', 'version' => 'integer'];
    }

    public static function activeFor(int $business): ?self
    {
        return static::where('business_id', $business)->where('active', true)
            ->orderByDesc('version')->first();
    }
}
