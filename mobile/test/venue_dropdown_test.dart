import 'dart:async';

import 'package:bpj/core/db/app_database.dart';
import 'package:bpj/features/runs/ui/session_edit_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';

import 'support/fake_api.dart';
import 'support/fake_api_phase3.dart';
import 'support/groups_test_support.dart';

/// D157: "+ Add new location" on [VenueDropdown], reached from the ad-hoc
/// run and series editors.
void main() {
  late AppDatabase db;
  late FakeAdapter adapter;

  setUp(() => db = memoryDb());
  tearDown(() => db.close());

  Finder venueDropdown() => find.byType(DropdownButtonFormField<String?>);
  Finder nameField() => find.widgetWithText(TextField, 'Name');

  Future<void> pumpNewRun(
    WidgetTester tester, {
    Map<String, Object> routes = const {},
  }) async {
    adapter = await prepareMember(
      tester,
      db,
      roles: const ['committee'],
      routes: {
        'GET /app/clubs/1/sessions': FakeResponse(200, {
          'items': <Object>[],
          'serverTime': '2026-10-07T12:00:00.000Z',
        }),
        ...routes,
      },
    );
    final router = GoRouter(
      routes: [
        GoRoute(path: '/', builder: (_, _) => const Scaffold()),
        GoRoute(path: '/new', builder: (_, _) => const SessionEditScreen()),
      ],
    );
    await pumpGroupsRouter(tester, db, adapter, router);
    unawaited(router.push('/new'));
    await settle(tester);
  }

  Future<void> openVenues(WidgetTester tester) async {
    await tester.ensureVisible(venueDropdown());
    await tester.tap(venueDropdown());
    await tester.pumpAndSettle();
  }

  Map<String, Object?> lastBody(String method) =>
      (adapter.requests.lastWhere((r) => r.method == method).data!
              as Map<Object?, Object?>)
          .cast<String, Object?>();

  testWidgets('offers "+ Add new location" alongside "No venue"', (
    tester,
  ) async {
    await pumpNewRun(tester);
    await openVenues(tester);
    // "No venue" is also this field's current (null) selection, so it shows
    // both behind the open menu and as a menu item.
    expect(find.text('No venue'), findsNWidgets(2));
    expect(find.text('+ Add new location'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('adding one posts it and selects it, without leaving the form', (
    tester,
  ) async {
    await pumpNewRun(
      tester,
      routes: {
        'POST /app/clubs/1/venues': FakeResponse(
          201,
          venueJson('new', name: 'The Pumping Station', address: null),
        ),
      },
    );
    await openVenues(tester);
    await tester.tap(find.text('+ Add new location').last);
    await tester.pumpAndSettle();
    expect(find.text('Add a location'), findsOneWidget);

    await tester.enterText(nameField(), 'The Pumping Station');
    await tester.tap(find.widgetWithText(FilledButton, 'Add'));
    await settle(tester);

    final body = lastBody('POST');
    expect(body['name'], 'The Pumping Station');
    expect(body['address'], isNull);
    expect(find.text('Location added'), findsOneWidget);
    // Still on the run form, now showing the new venue as selected.
    expect(find.text('Add ad-hoc run'), findsOneWidget);
    expect(find.text('The Pumping Station'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('Add is disabled until a name is entered', (tester) async {
    await pumpNewRun(tester);
    await openVenues(tester);
    await tester.tap(find.text('+ Add new location').last);
    await tester.pumpAndSettle();
    final addButton = tester.widget<FilledButton>(
      find.widgetWithText(FilledButton, 'Add'),
    );
    expect(addButton.onPressed, isNull);
    await unmount(tester);
  });

  testWidgets('cancelling the dialog leaves the selection alone', (
    tester,
  ) async {
    await pumpNewRun(tester);
    await openVenues(tester);
    await tester.tap(find.text('+ Add new location').last);
    await tester.pumpAndSettle();
    await tester.enterText(nameField(), 'Somewhere');
    await tester.tap(find.widgetWithText(TextButton, 'Cancel'));
    await tester.pumpAndSettle();
    expect(find.text('Add a location'), findsNothing);
    expect(adapter.requests.where((r) => r.method == 'POST'), isEmpty);
    await openVenues(tester);
    expect(find.text('No venue'), findsWidgets);
    await unmount(tester);
  });

  testWidgets('the run saves with the newly added venue', (tester) async {
    await pumpNewRun(
      tester,
      routes: {
        'POST /app/clubs/1/venues': FakeResponse(
          201,
          venueJson('new', name: 'The Pumping Station', address: null),
        ),
        'POST /app/clubs/1/sessions': FakeResponse(
          201,
          sessionJson(
            'x',
            localDate: '2026-11-01',
            seriesId: null,
            venueId: 'new',
          ),
        ),
      },
    );
    await tester.enterText(
      find.widgetWithText(TextFormField, 'Title'),
      'Social run',
    );
    await openVenues(tester);
    await tester.tap(find.text('+ Add new location').last);
    await tester.pumpAndSettle();
    await tester.enterText(nameField(), 'The Pumping Station');
    await tester.tap(find.widgetWithText(FilledButton, 'Add'));
    await settle(tester);

    await tester.tap(find.text('Save'));
    await settle(tester);
    expect(lastBody('POST')['venueId'], 'new');
    await unmount(tester);
  });
}
