<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** An achievement a member has earned (D144): awarded by the app or claimed by the member. */
final class MemberAchievement extends Model
{
    use HasUuids;
    use SoftDeletes;

    const SOURCE_APP = 'app';
    const SOURCE_MEMBER = 'member';
    const KEY_ONCE = 'once';

    protected $fillable = [
        'id', 'club_id', 'member_id', 'achievement_id', 'award_key', 'submission_id', 'source', 'earned_at',
        'event_name', 'event_date', 'finish_time_s', 'results_url', 'notes', 'celebrated_at',
    ];

    protected $casts = [
        'earned_at' => 'datetime',
        'celebrated_at' => 'datetime',
        'finish_time_s' => 'integer',
    ];

    public function achievement()
    {
        return $this->belongsTo(Achievement::class, 'achievement_id')->withTrashed();
    }
}
