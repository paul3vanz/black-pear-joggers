<?php

namespace App\Services\Achievements;

use App\Models\Achievement;
use App\Models\MemberAchievement;
use App\Models\SessionCheckIn;
use App\Services\NotificationPresenter;

/** JSON shapes for achievements and check-ins (contract: "Achievements" in api-contract.md). */
class AchievementPresenter
{
    public static function definition(Achievement $a): array
    {
        return [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
            'description' => $a->description,
            'category' => $a->category,
            'badge' => $a->badge,
            'level' => $a->level,
            'rule' => $a->rule,
            'count' => $a->param('count') !== null ? (int) $a->param('count') : null,
            'claimable' => (bool) $a->claimable,
            'repeat' => $a->repeats,
            'requires' => $a->requiredFields(),
            'sortOrder' => (int) $a->sort_order,
            'active' => (bool) $a->active,
            'updatedAt' => NotificationPresenter::time($a->updated_at),
        ];
    }

    /** A member's award. $public leaves out what only the member sees (notes, celebration). */
    public static function earned(MemberAchievement $row, bool $public = false): array
    {
        $definition = $row->achievement;
        $out = [
            'id' => $row->id,
            'achievementId' => $row->achievement_id,
            'code' => $definition ? $definition->code : null,
            'source' => $row->source,
            'earnedAt' => NotificationPresenter::time($row->earned_at),
            // The year of a yearly award ("2026"), else null.
            'period' => $definition && $definition->repeats === Achievement::REPEAT_YEARLY ? $row->award_key : null,
            'eventName' => $row->event_name,
            'eventDate' => $row->event_date ? substr((string) $row->event_date, 0, 10) : null,
            'finishTimeS' => $row->finish_time_s,
            'resultsUrl' => $row->results_url,
        ];

        if (!$public) {
            $out += [
                'submissionId' => $row->submission_id,
                'notes' => $row->notes,
                'celebratedAt' => NotificationPresenter::time($row->celebrated_at),
                'updatedAt' => NotificationPresenter::time($row->updated_at),
                'deletedAt' => NotificationPresenter::time($row->deleted_at),
            ];
        }

        return $out;
    }

    /** @param string[] $thankedLeaderIds */
    public static function checkIn(SessionCheckIn $row, array $thankedLeaderIds = []): array
    {
        return [
            'id' => $row->id,
            'sessionId' => $row->session_id,
            'sessionDate' => substr((string) $row->session_date, 0, 10),
            'attended' => (bool) $row->attended,
            'groupId' => $row->group_id,
            'led' => (bool) $row->led,
            'source' => $row->source,
            'confirmedAt' => NotificationPresenter::time($row->confirmed_at),
            'thankedLeaderIds' => array_values($thankedLeaderIds),
            'updatedAt' => NotificationPresenter::time($row->updated_at),
        ];
    }
}
