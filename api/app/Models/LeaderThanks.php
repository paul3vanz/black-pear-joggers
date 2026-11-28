<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One member thanking one leader for one run (D145). The message is for the leader only. */
final class LeaderThanks extends Model
{
    use HasUuids;

    protected $table = 'leader_thanks';

    protected $fillable = ['id', 'club_id', 'session_id', 'from_member_id', 'leader_member_id', 'message'];

    public function session()
    {
        return $this->belongsTo(ClubSession::class, 'session_id')->withTrashed();
    }
}
