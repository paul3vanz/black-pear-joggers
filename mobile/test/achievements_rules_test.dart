import 'package:bpj/core/db/app_database.dart';
import 'package:bpj/features/achievements/data/achievement_dtos.dart';
import 'package:bpj/features/achievements/logic/check_in_rules.dart';
import 'package:bpj/features/achievements/ui/achievement_badge.dart';
import 'package:bpj/features/achievements/ui/celebration.dart';
import 'package:bpj/features/groups/data/group_dtos.dart';
import 'package:bpj/features/groups/data/summary_dtos.dart';
import 'package:drift/drift.dart' show Value;
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_api.dart';
import 'support/fake_api_phase4.dart';

/// D143-D147: when "Did you make it?" is asked, who can be thanked, the next
/// milestone, finish times and badge asset fallbacks.
void main() {
  late AppDatabase db;
  setUp(() => db = memoryDb());
  tearDown(() => db.close());

  // The seeded run: 2026-10-12 18:00-19:30 UTC, ends stated.
  final start = DateTime.utc(2026, 10, 12, 18);
  final end = DateTime.utc(2026, 10, 12, 19, 30);

  Future<Session> run({
    String status = 'scheduled',
    bool noEnd = false,
    String? coordinator,
  }) async {
    await seedSession(
      db,
      'a',
      status: status,
      coordinatorMemberId: coordinator,
      coordinatorName: coordinator == null ? null : 'Cory Ord',
    );
    if (noEnd) {
      await db
          .update(db.sessions)
          .write(const SessionsCompanion(localEndTime: Value(null)));
    }
    return db.select(db.sessions).getSingle();
  }

  CheckInRow answered() => CheckInRow(
    sessionId: 'a',
    clubId: 1,
    attended: true,
    led: false,
    thankedLeaderIds: '',
    pending: false,
    updatedAt: end,
  );

  group('canCheckIn', () {
    test('from the start until a week later', () async {
      final s = await run();
      expect(canCheckIn(s, start.subtract(const Duration(minutes: 1))), false);
      expect(canCheckIn(s, start), true);
      expect(
        canCheckIn(s, start.add(const Duration(days: 6, hours: 23))),
        true,
      );
      expect(canCheckIn(s, start.add(checkInWindow)), false);
    });

    test('never for a cancelled run', () async {
      final s = await run(status: 'cancelled');
      expect(canCheckIn(s, end), false);
    });
  });

  group('checkInPromptDue', () {
    const going = SessionSummary(myStatus: 'going');

    test('after the end for members who said they would come', () async {
      final s = await run();
      expect(checkInPromptDue(s, going, null, end), true);
      expect(
        checkInPromptDue(
          s,
          going,
          null,
          end.subtract(const Duration(minutes: 1)),
        ),
        false,
      );
      expect(
        checkInPromptDue(s, const SessionSummary(myStatus: 'maybe'), null, end),
        true,
      );
      expect(
        checkInPromptDue(s, const SessionSummary(myLeading: true), null, end),
        true,
      );
    });

    test('not for no response, not going, or once answered', () async {
      final s = await run();
      expect(checkInPromptDue(s, const SessionSummary(), null, end), false);
      expect(
        checkInPromptDue(
          s,
          const SessionSummary(myStatus: 'not_going'),
          null,
          end,
        ),
        false,
      );
      expect(checkInPromptDue(s, going, answered(), end), false);
    });

    test('an hour after the start when the run has no stated end', () async {
      final s = await run(noEnd: true);
      expect(
        checkInPromptFrom(s)
            .isAtSameMomentAs(start.add(const Duration(hours: 1))),
        isTrue,
      );
      expect(
        checkInPromptDue(
          s,
          going,
          null,
          start.add(const Duration(minutes: 59)),
        ),
        false,
      );
      expect(
        checkInPromptDue(s, going, null, start.add(const Duration(hours: 1))),
        true,
      );
    });
  });

  group('leadersToThank', () {
    final groups = [
      Group.fromJson(
        groupJson('g1', leaders: [leaderJson('l1', name: 'Lee One')]),
      ),
      Group.fromJson(
        groupJson(
          'g2',
          leaders: [
            leaderJson('l2', name: 'Lou Two'),
            leaderJson('me', name: 'Me Myself'),
          ],
        ),
      ),
    ];

    test('the leaders of my group, then the coordinator', () async {
      final s = await run(coordinator: 'c1');
      final targets = leadersToThank(
        s,
        groups,
        myGroupId: 'g1',
        myMemberId: 'me',
      );
      expect([for (final t in targets) t.memberId], ['l1', 'c1']);
      expect(targets.last.role, 'Coordinator');
    });

    test('every leader when I had no group, never myself', () async {
      final s = await run();
      final targets = leadersToThank(s, groups, myMemberId: 'me');
      expect([for (final t in targets) t.memberId], ['l1', 'l2']);
    });

    test('nobody when the run had no leaders', () async {
      final s = await run();
      expect(leadersToThank(s, const [], myMemberId: 'me'), isEmpty);
    });
  });

  group('nextMilestone', () {
    AchievementDef def(String id, String rule, int? target) => AchievementDef(
      id: id,
      clubId: 1,
      code: id,
      name: id,
      description: '',
      category: 'participation',
      badge: 'shoe',
      rule: rule,
      target: target,
      claimable: false,
      repeat: 'once',
      requires: '',
      sortOrder: 0,
      active: true,
    );

    final defs = [
      def('s10', 'attended_sessions', 10),
      def('s25', 'attended_sessions', 25),
      def('y10', 'attended_sessions_year', 10),
      def('marathon', 'claim', null),
    ];

    test('the closest unearned target', () {
      final m = nextMilestone(defs, {}, attended: 7, thisYear: 2, led: 0)!;
      expect((m.def.id, m.current, m.target), ('s10', 7, 10));
    });

    test('skips earned ones and reached targets', () {
      final m = nextMilestone(
        defs,
        {'s10'},
        attended: 12,
        thisYear: 9,
        led: 0,
      )!;
      expect(m.def.id, 'y10');
    });

    test('null when nothing is left', () {
      expect(
        nextMilestone(
          defs,
          {'s10', 's25', 'y10'},
          attended: 30,
          thisYear: 30,
          led: 0,
        ),
        isNull,
      );
    });
  });

  test('finish times parse and format', () {
    expect(parseFinishTime('4:05:30'), 14730);
    expect(parseFinishTime('25:10'), 1510);
    expect(parseFinishTime('45'), 2700);
    expect(parseFinishTime(''), isNull);
    expect(parseFinishTime('1:75'), isNull);
    expect(parseFinishTime('abc'), isNull);
    expect(parseFinishTime('0:00'), isNull);
    expect(formatFinishTime(14730), '4:05:30');
    expect(formatFinishTime(1510), '25:10');
  });

  test('unknown badge keys and categories fall back to shipped art', () {
    expect(
      badgeGlyphAsset('exploration', 'pin'),
      'assets/badges/glyph_pin.svg',
    );
    expect(
      badgeGlyphAsset('exploration', 'rocket'),
      'assets/badges/glyph_globe.svg',
    );
    expect(
      badgeGlyphAsset('mystery', 'rocket'),
      'assets/badges/glyph_shoe.svg',
    );
    expect(badgeFrameAsset('mystery'), 'assets/badges/frame_participation.svg');
  });

  test('congratulations follow the rule', () {
    AchievementDef def(String rule, int? n, String name) => AchievementDef(
      id: 'x',
      clubId: 1,
      code: 'x',
      name: name,
      description: '',
      category: 'participation',
      badge: 'shoe',
      rule: rule,
      target: n,
      claimable: false,
      repeat: 'once',
      requires: '',
      sortOrder: 0,
      active: true,
    );
    expect(
      congratulation(def('attended_sessions', 10, '10 club runs')),
      "You've completed 10 BPJ club runs!",
    );
    expect(
      congratulation(def('claim', null, 'First marathon')),
      'Congratulations on your first marathon!',
    );
  });
}
