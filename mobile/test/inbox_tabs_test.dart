import 'package:bpj/core/db/app_database.dart';
import 'package:bpj/features/inbox/logic/inbox_folders.dart';
import 'package:bpj/features/inbox/ui/inbox_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_api.dart';
import 'support/fake_api_phase2.dart';
import 'support/fake_api_phase6.dart';
import 'support/groups_test_support.dart';

/// The Inbox's smart views: All, Chats, Updates, Runs (D121).
void main() {
  late AppDatabase db;

  setUp(() => db = memoryDb());
  tearDown(() => db.close());

  test('each category lands in one view besides All', () {
    for (final c in [
      'club_updates',
      'run_reminders',
      'group_matches',
      'my_group_changes',
      'leaders_needed',
      'group_messages',
    ]) {
      final homes = [
        for (final f in InboxFolder.values)
          if (f != InboxFolder.all && f.holds(c)) f,
      ];
      expect(homes, hasLength(1), reason: c);
      expect(InboxFolder.all.holds(c), isTrue);
    }
  });

  final allKinds = [
    inboxJson('u1', category: 'club_updates'),
    inboxJson('r1', category: 'run_reminders'),
    inboxJson(
      'r2',
      category: 'my_group_changes',
      readAt: '2026-10-05T11:00:00.000Z',
    ),
    inboxJson('c1', category: 'group_messages'),
    // The leaders thread (D125): an ask (leaders_needed) and a message
    // (group_messages) both open its chat, so they belong to Leaders only.
    inboxJson('l1', category: 'leaders_needed', route: '/runs/a/leaders-chat'),
    inboxJson('l2', category: 'group_messages', route: '/runs/a/leaders-chat'),
  ];

  Future<FakeAdapter> pumpInbox(
    WidgetTester tester, {
    List<Map<String, Object?>>? items,
  }) async {
    final adapter = await prepareMember(
      tester,
      db,
      routes: {
        'GET /app/clubs/1/notifications': FakeResponse(200, {
          'items': items ?? allKinds,
          'serverTime': '2026-10-07T12:00:00.000Z',
        }),
        'GET /app/clubs/1/threads': FakeResponse(200, threadsBody([])),
        'POST /app/clubs/1/notifications/read': const FakeResponse(204),
      },
    );
    await pumpGroupsApp(tester, db, adapter, const InboxScreen());
    return adapter;
  }

  Future<void> openTab(WidgetTester tester, InboxFolder f) async {
    await tester.tap(find.byKey(ValueKey('inbox-tab-${f.name}')));
    await tester.pumpAndSettle();
  }

  Finder tile(String id) => find.byKey(ValueKey('inbox-$id'));

  testWidgets(
    'tab labels stay on one line on a narrow phone at a big text size',
    (tester) async {
      tester.view.physicalSize = const Size(320, 640);
      tester.view.devicePixelRatio = 1;
      tester.platformDispatcher.textScaleFactorTestValue = 1.5;
      addTearDown(tester.view.reset);
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      await pumpInbox(tester);

      Size labelSize(InboxFolder f) => tester.getSize(
        find.descendant(
          of: find.byKey(ValueKey('inbox-tab-${f.name}')),
          matching: find.text(f.label),
        ),
      );
      // "All" cannot wrap, so every other label should be as tall as it.
      final oneLine = labelSize(InboxFolder.all).height;
      for (final f in InboxFolder.values) {
        expect(labelSize(f).height, oneLine, reason: '${f.label} wraps');
      }
      await unmount(tester);
    },
  );

  testWidgets('All shows everything; each tab filters', (tester) async {
    await pumpInbox(tester);
    for (final id in ['u1', 'r1', 'r2', 'c1', 'l1', 'l2']) {
      expect(tile(id), findsOneWidget, reason: id);
    }

    await openTab(tester, InboxFolder.updates);
    expect(tile('u1'), findsOneWidget);
    expect(tile('r1'), findsNothing);

    await openTab(tester, InboxFolder.runs);
    expect(tile('r1'), findsOneWidget);
    expect(tile('r2'), findsOneWidget);
    expect(tile('u1'), findsNothing);
    expect(tile('c1'), findsNothing);

    expect(tile('l1'), findsNothing); // an ask for leaders is not a run notice

    await openTab(tester, InboxFolder.chats);
    expect(tile('c1'), findsOneWidget);
    expect(tile('u1'), findsNothing);
    expect(tile('l2'), findsNothing);

    await openTab(tester, InboxFolder.leaders);
    expect(tile('l1'), findsOneWidget);
    expect(tile('l2'), findsOneWidget);
    expect(tile('c1'), findsNothing);
    await unmount(tester);
  });

  testWidgets(
    'leaders threads are listed under Leaders, group chats under Chats',
    (tester) async {
      final adapter = await prepareMember(
        tester,
        db,
        routes: {
          'GET /app/clubs/1/notifications': const FakeResponse(200, {
            'items': <Object?>[],
            'serverTime': '2026-10-07T12:00:00.000Z',
          }),
          'GET /app/clubs/1/threads': FakeResponse(
            200,
            threadsBody([
              threadJson('g1', label: '9:00-9:30/mi', lastBody: 'Group hello'),
              threadJson(
                'leaders:s1',
                label: 'Leaders',
                lastBody: 'Who can lead?',
                unreadCount: 2,
              ),
            ]),
          ),
        },
      );
      await pumpGroupsApp(tester, db, adapter, const InboxScreen());

      // Both in All; the dot is on Leaders and All (unread there).
      expect(find.textContaining('Group hello'), findsOneWidget);
      expect(find.textContaining('Who can lead?'), findsOneWidget);
      bool dot(InboxFolder f) => tester
          .widget<Badge>(find.byKey(ValueKey('inbox-tab-dot-${f.name}')))
          .isLabelVisible;
      expect(dot(InboxFolder.leaders), isTrue);
      expect(dot(InboxFolder.chats), isFalse);

      await openTab(tester, InboxFolder.chats);
      expect(find.textContaining('Group hello'), findsOneWidget);
      expect(find.textContaining('Who can lead?'), findsNothing);

      await openTab(tester, InboxFolder.leaders);
      expect(find.textContaining('Who can lead?'), findsOneWidget);
      expect(find.textContaining('Group hello'), findsNothing);
      await unmount(tester);
    },
  );

  testWidgets('a dot marks only the tabs with something unread', (
    tester,
  ) async {
    // Only the run notification r2 exists, and it is read.
    await pumpInbox(tester, items: [allKinds[2], allKinds[0]]);
    bool dot(InboxFolder f) => tester
        .widget<Badge>(find.byKey(ValueKey('inbox-tab-dot-${f.name}')))
        .isLabelVisible;
    expect(dot(InboxFolder.all), isTrue); // u1 is unread
    expect(dot(InboxFolder.updates), isTrue);
    expect(dot(InboxFolder.runs), isFalse);
    expect(dot(InboxFolder.chats), isFalse);
    await unmount(tester);
  });

  testWidgets('Mark all read inside a tab only marks that tab', (tester) async {
    final adapter = await pumpInbox(tester);
    await openTab(tester, InboxFolder.runs);
    await tester.tap(find.text('Mark all read'));
    await tester.pumpAndSettle();
    final posts = sent(adapter, 'POST', '/app/clubs/1/notifications/read');
    expect(posts, hasLength(1));
    expect(posts.single.data, {
      'ids': ['r1'],
    });
    await unmount(tester);
  });

  testWidgets('a tab with nothing in it says so', (tester) async {
    await pumpInbox(tester, items: [allKinds[0]]);
    await openTab(tester, InboxFolder.runs);
    expect(find.text(InboxFolder.runs.emptyText), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('swiping a row deletes it', (tester) async {
    final adapter = await pumpInbox(tester);
    adapter.routes['DELETE /app/clubs/1/notifications/u1'] = const FakeResponse(
      204,
    );

    await tester.drag(
      find.byKey(ValueKey('inbox-dismiss-u1')),
      const Offset(-500, 0),
    );
    await tester.pumpAndSettle();

    expect(tile('u1'), findsNothing);
    expect(
      sent(adapter, 'DELETE', '/app/clubs/1/notifications/u1'),
      hasLength(1),
    );
    await unmount(tester);
  });

  testWidgets('a swipe that the server refuses puts the row back', (
    tester,
  ) async {
    await pumpInbox(tester); // no DELETE route -> connection error

    await tester.drag(
      find.byKey(ValueKey('inbox-dismiss-u1')),
      const Offset(-500, 0),
    );
    await tester.pumpAndSettle();

    expect(tile('u1'), findsOneWidget);
    expect(find.text("Couldn't delete that"), findsOneWidget);
    await unmount(tester);
  });
}
