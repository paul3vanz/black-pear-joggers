<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One achievement a club offers (a definition, D144). What members earn is MemberAchievement. */
final class Achievement extends Model
{
    use HasUuids;
    use SoftDeletes;

    const REPEAT_ONCE = 'once';
    const REPEAT_YEARLY = 'yearly';
    const REPEAT_PER_EVENT = 'per_event';
    const REPEAT_ALWAYS = 'always';

    protected $fillable = [
        'id', 'club_id', 'code', 'name', 'description', 'category', 'badge', 'level',
        'rule', 'params', 'claimable', 'repeats', 'requires', 'sort_order', 'active',
    ];

    protected $casts = [
        'params' => 'array',
        'requires' => 'array',
        'claimable' => 'boolean',
        'active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function param(string $key, $default = null)
    {
        return ($this->params ?? [])[$key] ?? $default;
    }

    /** @return string[] */
    public function requiredFields(): array
    {
        return $this->requires ?? [];
    }
}
