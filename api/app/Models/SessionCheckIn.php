<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A member saying whether they made it to a run (D143). Not the RSVP: see SessionAttendee. */
final class SessionCheckIn extends Model
{
    use HasUuids;

    protected $table = 'session_check_ins';

    const SOURCE_MEMBER = 'member';

    protected $fillable = [
        'id',
        'club_id',
        'session_id',
        'member_id',
        'group_id',
        'session_date',
        'attended',
        'led',
        'source',
        'confirmed_at',
    ];

    protected $casts = [
        'attended' => 'boolean',
        'led' => 'boolean',
        'confirmed_at' => 'datetime',
    ];

    public function session()
    {
        return $this->belongsTo(ClubSession::class, 'session_id')->withTrashed();
    }
}
