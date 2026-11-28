import '../../../core/db/app_database.dart';
import '../../groups/data/group_dtos.dart';
import '../../groups/data/summary_dtos.dart';

/// How long after a run starts members can answer (and correct) "Did you make
/// it?". The server has the same rule (`AppCheckInController::WINDOW_DAYS`).
const checkInWindow = Duration(days: 7);

/// When the home-screen prompt starts asking: the end of the run, or an hour
/// after the start for a run with no stated end (its `endsAt` is start + 3 h).
DateTime checkInPromptFrom(Session s) => s.localEndTime != null
    ? s.endsAt
    : s.startsAt.add(const Duration(hours: 1));

/// Whether "Did you make it?" can be answered for this run now: it has
/// started, isn't cancelled and is less than a week old. Signing up isn't
/// needed.
bool canCheckIn(Session s, DateTime now) =>
    s.status != 'cancelled' &&
    !now.isBefore(s.startsAt) &&
    now.isBefore(s.startsAt.add(checkInWindow));

/// Whether the Runs tab should ask about this run: the member said they were
/// coming (or led), it's over, and they haven't answered yet.
bool checkInPromptDue(
  Session s,
  SessionSummary? summary,
  CheckInRow? checkIn,
  DateTime now,
) =>
    checkIn == null &&
    canCheckIn(s, now) &&
    !now.isBefore(checkInPromptFrom(s)) &&
    summary != null &&
    (summary.myLeading ||
        summary.myStatus == 'going' ||
        summary.myStatus == 'maybe');

/// Someone a member can thank for a run.
typedef ThankTarget = ({String memberId, String name, String role});

/// Who to offer thanks to: the leaders of the member's group, else every
/// leader of the run, then the coordinator. Never the member themselves.
List<ThankTarget> leadersToThank(
  Session session,
  List<Group> groups, {
  String? myGroupId,
  String? myMemberId,
}) {
  final mine = groups.where((g) => g.id == myGroupId && g.leaders.isNotEmpty);
  final source = mine.isNotEmpty ? mine : groups;
  final seen = <String>{};
  final out = <ThankTarget>[];
  for (final g in source) {
    for (final l in g.leaders) {
      if (l.memberId == myMemberId || !seen.add(l.memberId)) continue;
      out.add((memberId: l.memberId, name: l.displayName, role: 'Leader'));
    }
  }
  final coordinator = session.coordinatorMemberId;
  if (coordinator != null &&
      coordinator != myMemberId &&
      seen.add(coordinator)) {
    out.add((
      memberId: coordinator,
      name: session.coordinatorName ?? 'Coordinator',
      role: 'Coordinator',
    ));
  }
  return out;
}

/// The next attendance badge to aim for: "3 more runs to 10 club runs".
typedef Milestone = ({AchievementDef def, int current, int target});

/// The smallest not-yet-earned target of the run-count rules, with how far
/// along the member is. Null when there is nothing left (or no counts yet).
Milestone? nextMilestone(
  List<AchievementDef> defs,
  Set<String> earnedIds, {
  required int attended,
  required int thisYear,
  required int led,
}) {
  Milestone? best;
  for (final d in defs) {
    final target = d.target;
    if (!d.active || target == null || earnedIds.contains(d.id)) continue;
    final current = switch (d.rule) {
      'attended_sessions' => attended,
      'attended_sessions_year' => thisYear,
      'led_sessions' => led,
      _ => null,
    };
    if (current == null || current >= target) continue;
    final left = target - current;
    final bestLeft = best == null ? null : best.target - best.current;
    if (bestLeft == null || left < bestLeft) {
      best = (def: d, current: current, target: target);
    }
  }
  return best;
}

/// The earned achievement ids for "earned this year" yearly badges count only
/// the current period; other repeat kinds count any award.
Set<String> earnedIds(List<MyAchievement> mine, {required int year}) => {
  for (final a in mine)
    if (a.period == null || a.period == '$year') a.achievementId,
};
