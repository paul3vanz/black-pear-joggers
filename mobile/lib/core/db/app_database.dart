import 'dart:async';
import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:drift/drift.dart';
import 'package:drift_flutter/drift_flutter.dart';
import 'package:riverpod_annotation/riverpod_annotation.dart';

import '../auth/accounts_controller.dart';
import 'tables.dart';

part 'app_database.g.dart';

/// The local SQLite database for ONE signed-in account.
///
/// Drift ≈ Drizzle + live queries: `select(...).watch()` returns a `Stream` that emits
/// again whenever the table changes, which is how the UI stays in sync offline
/// (like a `useQuery` that re-renders on cache writes).
@DriftDatabase(
  tables: [
    Memberships,
    Profiles,
    Posts,
    InboxItems,
    SyncCursors,
    Venues,
    SessionSeries,
    Sessions,
    SessionPlans,
    MyAttendance,
    Preferences,
    GroupMessages,
    ThreadStates,
    MemberCards,
    MemberProfiles,
    EventLocations,
    StandardsCache,
    SeriesFollows,
    CheckIns,
    AchievementDefs,
    MyAchievements,
    PendingClaims,
    AchievementCache,
  ],
)
class AppDatabase extends _$AppDatabase {
  AppDatabase(super.e);

  /// Opens (creating if needed) the database file for [sub]; see [databaseNameFor].
  AppDatabase.forAccount(String sub)
    : super(driftDatabase(name: databaseNameFor(sub)));

  @override
  int get schemaVersion => 18;

  /// Diagnostics hook (D100): told about every successful open, with the
  /// from/to versions when it migrated. Set once in `main`; null in tests.
  static void Function(OpeningDetails details)? onOpened;

  @override
  MigrationStrategy get migration => MigrationStrategy(
    beforeOpen: (details) async => onOpened?.call(details),
    onCreate: (m) => m.createAll(),
    onUpgrade: (m, from, to) async {
      // v2 (Phase 2): club updates, inbox and sync cursors.
      if (from < 2) {
        await m.createTable(posts);
        await m.createTable(inboxItems);
        await m.createTable(syncCursors);
      }
      // v3 (Phase 3): club runs schedule.
      if (from < 3) {
        await m.createTable(venues);
        await m.createTable(sessionSeries);
        await m.createTable(sessions);
      }
      // v4 (Phase 4): groups, attendance, cached plan and preferences. A v<3
      // database just created `sessions` with the new columns already.
      if (from == 3) {
        await m.addColumn(sessions, sessions.groupsJson);
        await m.addColumn(sessions, sessions.summaryJson);
      }
      if (from < 4) {
        await m.createTable(sessionPlans);
        await m.createTable(myAttendance);
        await m.createTable(preferences);
      }
      // v5 (Phase 6): group chat messages and per-thread state.
      if (from < 5) {
        await m.createTable(groupMessages);
        await m.createTable(threadStates);
      }
      // v6 (D47/D49): runs may have no end time, series/runs get an image URL. SQLite
      // can't relax NOT NULL in place, so `alterTable` rebuilds the table and copies
      // the rows across (like a SQL migration that renames, recreates and INSERT…SELECTs).
      // A database older than v3 just created these tables in their v6 shape above.
      if (from >= 3 && from < 6) {
        await m.alterTable(
          TableMigration(
            sessionSeries,
            newColumns: [sessionSeries.imageUrl, sessionSeries.usesRoutes],
          ),
        );
        await m.alterTable(
          TableMigration(
            sessions,
            newColumns: [
              sessions.imageUrl,
              sessions.routesJson,
              // Added by later versions; this rebuild copies the current columns.
              sessions.ownImageUrl,
              sessions.websiteUrl,
              sessions.usesRoutes,
            ],
          ),
        );
      }
      // v7 (Phase 6.5): member photo/bio cards. New tables only, existing rows
      // are untouched.
      if (from < 7) {
        await m.createTable(memberCards);
        await m.createTable(memberProfiles);
      }
      // v8 (Phase 8b): club event locations (parkruns, races). A new table
      // only: existing rows are untouched, the first refresh fills it.
      if (from < 8) {
        await m.createTable(eventLocations);
      }
      // v9 (Phase 9b): cached club standards. A new table only: existing rows
      // are untouched, the first refresh fills it.
      if (from < 9) {
        await m.createTable(standardsCache);
      }
      // v10 (D111): "days I may lead" on the cached preferences. A database older
      // than v4 just created `preferences` with the column, so only v4-v9 add it.
      if (from >= 4 && from < 10) {
        // Defensive: look at the real table first so a half-built file (or a
        // hand-made test fixture without it) can't abort the whole upgrade.
        final cols = await customSelect('PRAGMA table_info(preferences)').get();
        if (cols.isEmpty) {
          await m.createTable(preferences);
        } else if (!cols.any((c) => c.read<String>('name') == 'lead_days')) {
          await m.addColumn(preferences, preferences.leadDays);
        }
      }
      // v11 (D115): "days I run" next to "days I may lead". Same defensive check;
      // a v<4 database (or one the v10 step just created the table for) has it.
      if (from >= 4 && from < 11) {
        final cols = await customSelect('PRAGMA table_info(preferences)').get();
        if (!cols.any((c) => c.read<String>('name') == 'run_days')) {
          await m.addColumn(preferences, preferences.runDays);
        }
      }
      // v12 (D117): the caller's follow / auto / hide per series. A new table
      // only: existing rows are untouched, the first refresh fills it.
      if (from < 12) {
        await m.createTable(seriesFollows);
      }
      // v13 (D130): routes set for a run, cached as JSON on the session. A
      // database older than v3 just created `sessions` with the column.
      if (from >= 3 && from < 13) {
        final cols = await customSelect('PRAGMA table_info(sessions)').get();
        if (cols.isEmpty) {
          await m.createTable(sessions);
        } else if (!cols.any((c) => c.read<String>('name') == 'routes_json')) {
          await m.addColumn(sessions, sessions.routesJson);
        }
      }
      // v14 (D131): a run's own image (overrides the series') and website link.
      // A database older than v3 just created `sessions` with the columns.
      if (from >= 3 && from < 14) {
        final cols = await customSelect('PRAGMA table_info(sessions)').get();
        final names = {for (final c in cols) c.read<String>('name')};
        if (names.isEmpty) {
          await m.createTable(sessions);
        } else {
          if (!names.contains('own_image_url')) {
            await m.addColumn(sessions, sessions.ownImageUrl);
          }
          if (!names.contains('website_url')) {
            await m.addColumn(sessions, sessions.websiteUrl);
          }
        }
      }
      // v15 (D140): whether a run (and its series) has set routes.
      if (from >= 3 && from < 15) {
        Future<bool> hasColumn(String table) async {
          final cols = await customSelect('PRAGMA table_info($table)').get();
          return cols.any((c) => c.read<String>('name') == 'uses_routes');
        }

        Future<bool> exists(String table) async =>
            (await customSelect('PRAGMA table_info($table)').get()).isNotEmpty;

        if (!await exists('sessions')) {
          await m.createTable(sessions);
        } else if (!await hasColumn('sessions')) {
          await m.addColumn(sessions, sessions.usesRoutes);
        }
        if (!await exists('session_series')) {
          await m.createTable(sessionSeries);
        } else if (!await hasColumn('session_series')) {
          await m.addColumn(sessionSeries, sessionSeries.usesRoutes);
        }
      }
      // v16 (D143-D146): check-ins, achievements, offline claims and small
      // achievement documents. New tables only: the first refresh fills them.
      if (from < 16) {
        await m.createTable(checkIns);
        await m.createTable(achievementDefs);
        await m.createTable(myAchievements);
        await m.createTable(pendingClaims);
        await m.createTable(achievementCache);
      }
      // v17 (D160): whether checking into a run (and its series) counts
      // towards club run achievements, e.g. parkrun tourism opts out.
      if (from < 17) {
        await m.addColumn(sessions, sessions.countsForAchievements);
        await m.addColumn(sessionSeries, sessionSeries.countsForAchievements);
      }
      // v18 (D162): a series can have its own coordinator (the coach, for a
      // coached session), copied onto the runs it generates.
      if (from < 18) {
        await m.addColumn(sessionSeries, sessionSeries.coordinatorMemberId);
        await m.addColumn(sessionSeries, sessionSeries.coordinatorName);
      }
    },
  );

  /// Deletes every cached row (e.g. on sign-out) without removing the file.
  Future<void> clearAll() => transaction(() async {
    for (final table in allTables) {
      await delete(table).go();
    }
  });
}

/// File name (without `.sqlite`) for an account's database. A hash keeps the raw
/// Auth0 `sub` (`google-oauth2|123…`) out of file names and avoids illegal characters.
String databaseNameFor(String sub) {
  final hex = sha256.convert(utf8.encode(sub)).toString();
  return 'bpj_${hex.substring(0, 16)}';
}

/// The database for the active account. Watching [activeSubProvider] means switching
/// account disposes (closes) this database and opens the other account's file, and
/// every provider that watches this one rebuilds, so users' data never mix.
///
/// Only read this while signed in; the router guarantees that for app screens.
@Riverpod(keepAlive: true)
AppDatabase appDatabase(Ref ref) {
  final sub = ref.watch(activeSubProvider);
  if (sub == null) {
    throw StateError('appDatabase read while no account is signed in');
  }
  final db = AppDatabase.forAccount(sub);
  // A database that never opened can throw when closed; nobody can act on that.
  ref.onDispose(
    () => unawaited(db.close().then((_) {}, onError: (Object _) {})),
  );
  return db;
}
