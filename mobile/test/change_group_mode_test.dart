import 'dart:async';

import 'package:bpj/core/db/app_database.dart';
import 'package:bpj/features/runs/data/run_dtos.dart';
import 'package:bpj/features/runs/ui/session_edit_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';

import 'support/fake_api.dart';
import 'support/fake_api_phase3.dart';
import 'support/groups_test_support.dart';

/// D158: changing a run's groupMode after creation.
void main() {
  late AppDatabase db;
  late FakeAdapter adapter;

  setUp(() => db = memoryDb());
  tearDown(() => db.close());

  Map<String, Object?> session(
    String id, {
    required String localDate,
    required String groupMode,
  }) => {
    ...sessionJson(id, localDate: localDate, groupMode: groupMode),
    'groups': <Object>[],
    'summary': null,
  };

  Future<void> seed(String id, String groupMode) => db
      .into(db.sessions)
      .insert(
        SessionDto.fromJson(
          session(id, localDate: '2026-10-12', groupMode: groupMode),
        ).toCompanion(1),
      );

  Future<void> pumpEdit(
    WidgetTester tester, {
    required String sessionId,
    Map<String, Object> routes = const {},
  }) async {
    adapter = await prepareMember(
      tester,
      db,
      roles: const ['committee'],
      routes: routes,
    );
    final router = GoRouter(
      routes: [
        GoRoute(path: '/', builder: (_, _) => const Scaffold()),
        GoRoute(
          path: '/edit',
          builder: (_, _) => SessionEditScreen(sessionId: sessionId),
        ),
      ],
    );
    await pumpGroupsRouter(tester, db, adapter, router);
    unawaited(router.push('/edit'));
    await settle(tester);
  }

  Finder modeDropdown() => find.byType(DropdownButtonFormField<String>);

  Future<void> openModes(WidgetTester tester) async {
    await tester.ensureVisible(modeDropdown());
    await tester.tap(modeDropdown());
    await tester.pumpAndSettle();
  }

  Map<String, Object?> lastBody(String method) =>
      (adapter.requests.lastWhere((r) => r.method == method).data!
              as Map<Object?, Object?>)
          .cast<String, Object?>();

  testWidgets('offers every mode but Race when editing', (tester) async {
    await tester.runAsync(() => seed('a', 'paced'));
    await pumpEdit(tester, sessionId: 'a');
    await openModes(tester);
    expect(find.text('Open run'), findsOneWidget);
    expect(find.text('Routes'), findsOneWidget);
    expect(find.text('Race'), findsNothing);
    await unmount(tester);
  });

  testWidgets('a race shows a fixed, unpickable format', (tester) async {
    await tester.runAsync(() => seed('r', 'race'));
    await pumpEdit(tester, sessionId: 'r');
    expect(modeDropdown(), findsNothing);
    expect(find.text('Race'), findsOneWidget);
    expect(find.text("A race's format can't be changed."), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('changing it sends the new groupMode and saves', (
    tester,
  ) async {
    await tester.runAsync(() => seed('a', 'paced'));
    await pumpEdit(
      tester,
      sessionId: 'a',
      routes: {
        'PATCH /app/clubs/1/sessions/a': FakeResponse(
          200,
          session('a', localDate: '2026-10-12', groupMode: 'open'),
        ),
      },
    );
    await openModes(tester);
    await tester.tap(find.text('Open run').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Save'));
    await settle(tester);
    expect(lastBody('PATCH')['groupMode'], 'open');
    await unmount(tester);
  });

  testWidgets("a blocked change surfaces the server's message", (
    tester,
  ) async {
    await tester.runAsync(() => seed('a', 'routes'));
    const message =
        "Remove this run's existing groups before changing its format.";
    await pumpEdit(
      tester,
      sessionId: 'a',
      routes: {
        'PATCH /app/clubs/1/sessions/a': const FakeResponse(422, {
          'error': 'validation_failed',
          'message': message,
          'errors': {
            'groupMode': [message],
          },
        }),
      },
    );
    await openModes(tester);
    await tester.tap(find.text('Events (e.g. parkrun)').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Save'));
    await settle(tester);
    expect(find.text(message), findsOneWidget);
    await unmount(tester);
  });
}
