import 'package:bpj/core/db/app_database.dart';
import 'package:bpj/features/achievements/data/achievement_dtos.dart';
import 'package:bpj/features/achievements/ui/achievement_badge.dart';
import 'package:bpj/features/achievements/ui/achievements_providers.dart';
import 'package:bpj/features/achievements/ui/celebration.dart';
import 'package:bpj/features/achievements/ui/check_in_card.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_api.dart';
import 'support/fake_api_achievements.dart';
import 'support/fake_api_phase4.dart';
import 'support/groups_test_support.dart';

/// D143-D148 on screen: "Did you make it?", thanking the leader, the Runs tab
/// prompt and the one-time celebration.
void main() {
  late AppDatabase db;
  setUp(() => db = memoryDb());
  tearDown(() => db.close());

  // Half an hour after the seeded run (18:00-19:30 UTC) ended.
  final afterRun = DateTime.utc(2026, 10, 12, 20);

  Future<Session> seedRun({String? myStatus = 'going'}) async {
    await seedSession(
      db,
      'a',
      groups: [
        groupJson('g1', leaders: [leaderJson('l1', name: 'Lee Leader')]),
      ],
      summary: summaryJson(myStatus: myStatus, myGroupId: 'g1'),
    );
    return db.select(db.sessions).getSingle();
  }

  Future<void> pump(WidgetTester tester, FakeAdapter adapter, Widget child) =>
      pumpGroupsApp(
        tester,
        db,
        adapter,
        Scaffold(body: ListView(children: [child])),
        now: afterRun,
      );

  testWidgets('yes, then thank the leader with a note', (tester) async {
    final adapter = await prepareMember(
      tester,
      db,
      routes: {
        'PUT /app/clubs/1/sessions/a/check-in': FakeResponse(200, {
          'checkIn': checkInJson('a', groupId: 'g1'),
          'awarded': <Object>[],
        }),
        'GET /app/clubs/1/achievements/mine': FakeResponse(200, mineJson([])),
        'POST /app/clubs/1/sessions/a/thanks': const FakeResponse(201, {
          'id': 't1',
        }),
      },
    );
    final session = (await tester.runAsync(seedRun))!;
    await pump(tester, adapter, CheckInCard(session: session));

    expect(find.text('Did you make it?'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('checkInYes')));
    await settle(tester);

    expect(find.text('Thank Lee Leader?'), findsOneWidget);
    await tester.enterText(
      find.byKey(const ValueKey('thanksNote')),
      'Great pacing!',
    );
    await tester.tap(find.byKey(const ValueKey('thanksSend')));
    await settle(tester);

    final thanks = sent(adapter, 'POST', '/app/clubs/1/sessions/a/thanks');
    expect(thanks.single.data, {
      'leaderMemberId': 'l1',
      'message': 'Great pacing!',
    });
    expect(find.text('You made it. Nice one!'), findsOneWidget);
    expect(find.text('Thanked'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('no needs no thanks, and can be changed', (tester) async {
    final adapter = await prepareMember(
      tester,
      db,
      routes: {
        'PUT /app/clubs/1/sessions/a/check-in': () => FakeResponse(200, {
          'checkIn': checkInJson('a', attended: false),
          'awarded': <Object>[],
        }),
      },
    );
    final session = (await tester.runAsync(seedRun))!;
    await pump(tester, adapter, CheckInCard(session: session));

    await tester.tap(find.byKey(const ValueKey('checkInNo')));
    await settle(tester);
    expect(find.text('Thank Lee Leader?'), findsNothing);
    expect(find.text("You didn't make it this time."), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('checkInChange')));
    await tester.pump();
    expect(find.byKey(const ValueKey('checkInYes')), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('the Runs prompt asks about runs you said you would come to', (
    tester,
  ) async {
    final adapter = await prepareMember(
      tester,
      db,
      routes: {
        'PUT /app/clubs/1/sessions/a/check-in': FakeResponse(200, {
          'checkIn': checkInJson('a', attended: false),
          'awarded': <Object>[],
        }),
      },
    );
    await tester.runAsync(seedRun);
    await pump(tester, adapter, const CheckInPrompts());

    expect(find.text('Did you make it to Monday club run?'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('checkInNo')));
    await settle(tester);
    expect(find.byKey(const ValueKey('checkInPrompts')), findsNothing);
    await unmount(tester);
  });

  testWidgets('no prompt when you never said you were coming', (tester) async {
    final adapter = await prepareMember(tester, db);
    await tester.runAsync(() => seedRun(myStatus: null));
    await pump(tester, adapter, const CheckInPrompts());
    expect(find.byKey(const ValueKey('checkInPrompts')), findsNothing);
    await unmount(tester);
  });

  testWidgets('a new badge is celebrated once', (tester) async {
    final adapter = await prepareMember(
      tester,
      db,
      routes: {
        'POST /app/clubs/1/achievements/mine/celebrated': const FakeResponse(
          204,
        ),
      },
    );
    await tester.runAsync(() async {
      await db
          .into(db.achievementDefs)
          .insert(
            achievementDefFromJson(
              defJson('d10', name: '10 club runs', level: '10', count: 10),
              1,
            ),
          );
      await db
          .into(db.myAchievements)
          .insert(EarnedDto.fromJson(earnedJson('e1', 'd10')).toCompanion(1));
    });
    tallSurface(tester);
    await tester.pumpWidget(
      ProviderScope(
        overrides: groupsOverrides(db, fakeDio(adapter), now: afterRun),
        child: const MaterialApp(
          home: CelebrationHost(child: Scaffold(body: Text('Home'))),
        ),
      ),
    );
    await settle(tester);

    expect(find.text('10 club runs'), findsOneWidget);
    expect(find.text("You've completed 10 BPJ club runs!"), findsOneWidget);
    expect(find.byType(AchievementBadge), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('celebrationClose')));
    await settle(tester);
    expect(find.text('10 club runs'), findsNothing);

    final row = (await tester.runAsync(
      () => db.select(db.myAchievements).getSingle(),
    ))!;
    expect(row.celebratedAt, isNotNull);
    expect(
      sent(adapter, 'POST', '/app/clubs/1/achievements/mine/celebrated'),
      hasLength(1),
    );
    await unmount(tester);
  });

  testWidgets('the pop-up waits while the thanks sheet is open', (
    tester,
  ) async {
    final adapter = await prepareMember(tester, db);
    final container = ProviderContainer(
      overrides: groupsOverrides(db, fakeDio(adapter), now: afterRun),
    );
    addTearDown(container.dispose);
    await tester.runAsync(() async {
      await db
          .into(db.achievementDefs)
          .insert(achievementDefFromJson(defJson('d1', count: 1), 1));
      await db
          .into(db.myAchievements)
          .insert(EarnedDto.fromJson(earnedJson('e1', 'd1')).toCompanion(1));
    });
    container.read(celebrationPauseProvider.notifier).hold();
    tallSurface(tester);
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: container,
        child: const MaterialApp(
          home: CelebrationHost(child: Scaffold(body: Text('Home'))),
        ),
      ),
    );
    await settle(tester);
    expect(find.byKey(const ValueKey('celebrationClose')), findsNothing);

    container.read(celebrationPauseProvider.notifier).release();
    await settle(tester);
    expect(find.byKey(const ValueKey('celebrationClose')), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('badges render earned and locked', (tester) async {
    await tester.pumpWidget(
      const MaterialApp(
        home: Row(
          children: [
            AchievementBadge(
              category: 'distance',
              badge: 'road',
              level: '26.2',
            ),
            AchievementBadge(
              category: 'exploration',
              badge: 'nope',
              earned: false,
            ),
          ],
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('26.2'), findsOneWidget);
    expect(find.byIcon(Icons.lock_outline), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
