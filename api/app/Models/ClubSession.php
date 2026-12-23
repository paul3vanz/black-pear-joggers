<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One dated club run. Named ClubSession (table `sessions`) to avoid clashing
 * with PHP/Lumen sessions.
 */
final class ClubSession extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected $table = 'sessions';

    const STATUS_SCHEDULED = 'scheduled';
    const STATUS_CANCELLED = 'cancelled';

    protected $attributes = [
        'status' => 'scheduled',
        'is_detached' => false,
        'has_end' => true,
        'uses_routes' => true,
        'counts_for_achievements' => true,
    ];

    protected $fillable = [
        'id',
        'club_id',
        'series_id',
        'occurrence_date',
        'starts_at',
        'ends_at',
        'local_date',
        'local_start_time',
        'local_end_time',
        'has_end',
        'venue_id',
        'title',
        'notes',
        'image_url',
        'website_url',
        'group_mode',
        'coordinator_member_id',
        'status',
        'cancel_reason',
        'is_detached',
        'uses_routes',
        'counts_for_achievements',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'is_detached' => 'boolean',
        'has_end' => 'boolean',
        'uses_routes' => 'boolean',
        'counts_for_achievements' => 'boolean',
    ];

    public function localDateYmd(): string
    {
        return substr((string) $this->attributes['local_date'], 0, 10);
    }

    public function occurrenceYmd(): ?string
    {
        $value = $this->attributes['occurrence_date'] ?? null;

        return $value ? substr((string) $value, 0, 10) : null;
    }

    /** Bumps updated_at so `?since=` sync delivers a change to groups, leaders or attendance. */
    public function touchForChange(): void
    {
        $this->updated_at = \Illuminate\Support\Carbon::now();
        $this->save();
    }

    /**
     * A coached (`single`) session whose coordinator is its coach (D162): somebody is already
     * in charge, so nobody is asked to lead it and its group is never "waiting for a leader".
     */
    public function hasCoach(): bool
    {
        return $this->group_mode === 'single' && $this->coordinator_member_id !== null;
    }

    /** True when a pace group in this run needs a leader (paced and single group modes, unless it has its coach). */
    public function expectsLeaders(): bool
    {
        return in_array($this->group_mode, ['paced', 'single'], true) && !$this->hasCoach();
    }

    /** True for `events` and `race` runs: groups are events, with no pace, leaders or pace-group notifications. */
    public function isEventMode(): bool
    {
        return in_array($this->group_mode, SessionSeries::EVENT_MODES, true);
    }

    /**
     * True for `everyone` and `social` runs: no leaders or pace groups,
     * everybody going is in one shared group. `social` (D159) is the same
     * mechanism with different copy, for a one-off that isn't a run at all
     * (a chip night, the Christmas party).
     */
    public function isEveryoneMode(): bool
    {
        return in_array($this->group_mode, ['everyone', 'social'], true);
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /** A session is past once it has ended. */
    public function hasEnded(): bool
    {
        return $this->ends_at !== null && $this->ends_at->lt(\Illuminate\Support\Carbon::now());
    }

    public function groups()
    {
        return $this->hasMany(SessionGroup::class, 'session_id');
    }

    public function routes()
    {
        return $this->hasMany(SessionRoute::class, 'session_id');
    }

    public function attendees()
    {
        return $this->hasMany(SessionAttendee::class, 'session_id');
    }

    public function series()
    {
        return $this->belongsTo(SessionSeries::class, 'series_id')->withTrashed();
    }

    public function coordinator()
    {
        return $this->belongsTo(ClubMember::class, 'coordinator_member_id')->withTrashed();
    }
}
