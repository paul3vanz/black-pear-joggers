<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesGroups;
use App\Models\Athlete;
use App\Models\ClubMember;
use App\Services\AppUsage;
use App\Services\MemberPresenter;
use Illuminate\Http\Request;

/**
 * Committee tools: search members and manage their roles (Phase 4).
 * Never returns urn or date of birth.
 */
class AppMemberController extends Controller
{
    use ManagesGroups;

    const ROLES = ['leader', 'committee', 'admin'];
    const MAX = 50;
    const MAX_UNREGISTERED = 20;
    const MIN_UNREGISTERED_QUERY = 2;

    private function item(ClubMember $member, ?bool $hasApp = null): array
    {
        return [
            'memberId' => $member->id,
            'displayName' => $member->display_name,
            'status' => $member->status,
            'roles' => array_values($member->roles ?? []),
            'hasApp' => $hasApp ?? isset(AppUsage::memberIdsWithApp((int) $member->club_id, [$member->id])[$member->id]),
        ];
    }

    /**
     * @OA\Get(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/members",
     *   summary="Search club members by name (committee/admin). Max 50. With unregistered=1 and a name of two or more characters the response also has `unregistered`: athletes (current first, any status) who have no club member row yet (never linked), up to 20, to be named a leader by athleteId.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="q", in="query", required=false, @OA\Schema(type="string")),
     *   @OA\Parameter(name="limit", in="query", required=false, @OA\Schema(type="integer")),
     *   @OA\Parameter(name="unregistered", in="query", required=false, @OA\Schema(type="boolean")),
     *   @OA\Response(response=200, description="{ items: [{ memberId, displayName, status, roles, hasApp }], unregistered?: [{ athleteId, displayName, status }] }"),
     *   @OA\Response(response=403, description="Not a committee member or admin"),
     * )
     */
    public function index(Request $request)
    {
        $club = $request->attributes->get('club');

        if (!$this->isManager($request->attributes->get('member'))) {
            return $this->forbidden('Only the committee can list members.');
        }

        $validator = $this->makeValidator($request->query(), [
            'q' => 'nullable|string|max:100',
            'limit' => 'nullable|integer|min:1',
            'unregistered' => 'nullable|in:0,1,true,false',
        ]);

        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        $limit = min(self::MAX, max(1, (int) $request->query('limit', self::MAX)));
        $query = ClubMember::where('club_id', $club->id);
        $q = trim((string) $request->query('q', ''));

        if ($q !== '') {
            $query->where('display_name', 'like', '%' . $this->escapeLike($q) . '%');
        }

        $members = $query->orderBy('display_name')->orderBy('id')->limit($limit)->get();
        $withApp = AppUsage::memberIdsWithApp($club->id, $members->pluck('id')->all());

        $body = [
            'items' => $members->map(function ($member) use ($withApp) {
                return $this->item($member, isset($withApp[$member->id]));
            })->all(),
        ];

        // Opt-in, so installed apps that only know `items` are unaffected.
        if (filter_var($request->query('unregistered', false), FILTER_VALIDATE_BOOLEAN)) {
            $body['unregistered'] = $this->unregistered($club, $q);
        }

        return response()->json($body);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Athletes (any status, current ones first) who have no club_members row yet, i.e. never linked
     * on the website or in the app. Only found by a name search (two characters or more), since
     * the athletes table is large; every word typed must match a first or last name. Never returns
     * urn or date of birth.
     *
     * @return array<int, array{athleteId: int, displayName: string, status: string}>
     */
    private function unregistered($club, string $q): array
    {
        if (mb_strlen($q) < self::MIN_UNREGISTERED_QUERY) {
            return [];
        }

        $query = Athlete::with(['membership', 'payments'])
            ->whereNotIn('id', ClubMember::withTrashed()->where('club_id', $club->id)->select('athlete_id'));

        foreach (preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%' . $this->escapeLike($word) . '%';
            $query->where(function ($where) use ($like) {
                $where->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like);
            });
        }

        // Any status: `active` (a paid payment in the first payments row, or a registered competitive
        // membership) is only an approximation, so filtering on it hid real members. Current ones first.
        return $query->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit(200)->get()
            ->map(function ($athlete) {
                return [
                    'athleteId' => (int) $athlete->id,
                    'displayName' => trim($athlete->first_name . ' ' . $athlete->last_name),
                    'status' => MemberPresenter::statusFor($athlete),
                ];
            })
            ->sortBy(function ($item) {
                return $item['status'] === 'active' ? 0 : 1; // stable: name order is kept within each
            })
            ->take(self::MAX_UNREGISTERED)
            ->values()->all();
    }

    /**
     * @OA\Patch(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/members/{memberId}/roles",
     *   summary="Replace a member's roles. Committee/admin manage leader; only admin manages committee and admin.",
     *   security={{"bearerAuth":{}}},
     *   @OA\RequestBody(required=true, @OA\JsonContent(@OA\Property(property="roles", type="array", @OA\Items(type="string")))),
     *   @OA\Response(response=200, description="The member item"),
     *   @OA\Response(response=403, description="Not allowed"),
     *   @OA\Response(response=404, description="No such member in this club"),
     *   @OA\Response(response=422, description="Unknown role"),
     * )
     */
    public function updateRoles(Request $request, $clubId, $memberId)
    {
        $club = $request->attributes->get('club');
        $caller = $request->attributes->get('member');

        if (!$this->isManager($caller)) {
            return $this->forbidden('Only the committee can change roles.');
        }

        $target = ClubMember::where('club_id', $club->id)->find($memberId);

        if (!$target) {
            return $this->notFound('No such member.');
        }

        $validator = $this->makeValidator($request->all(), [
            'roles' => 'present|array',
            'roles.*' => 'required|string|in:' . implode(',', self::ROLES),
        ]);

        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        $new = array_values(array_unique($request->input('roles')));
        $old = $target->roles ?? [];
        $changed = array_merge(array_diff($new, $old), array_diff($old, $new));

        if (array_intersect($changed, ['committee', 'admin']) && !$caller->hasRole('admin')) {
            return $this->forbidden('Only an admin can grant or remove the committee and admin roles.');
        }

        // Keep a stable order: leader, committee, admin.
        $target->roles = array_values(array_intersect(self::ROLES, $new));
        $target->save();

        return response()->json($this->item($target->fresh()));
    }
}
