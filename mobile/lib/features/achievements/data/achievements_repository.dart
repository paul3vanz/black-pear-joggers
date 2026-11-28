import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:drift/drift.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:uuid/uuid.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_exception.dart';
import '../../../core/api/json.dart';
import '../../../core/db/app_database.dart';
import 'achievement_dtos.dart';

/// How a write that may be queued ended (check-ins and claims).
enum WriteOutcome {
  /// The server has it.
  saved,

  /// Kept on the phone and sent when back online.
  queued,

  /// The server refused it; [AchievementWrite.error] says why.
  rejected,
}

class AchievementWrite {
  const AchievementWrite(
    this.outcome, {
    this.error,
    this.awarded = const [],
    this.already = const [],
  });

  final WriteOutcome outcome;
  final ApiException? error;

  /// Awards earned by this write (each will be celebrated once).
  final List<EarnedDto> awarded;

  /// Codes of claimed achievements the member already had.
  final List<String> already;
}

/// "Did you make it?", thanks and achievements (D143-D147). Same shape as the
/// other repositories: screens watch Drift, writes land locally first and are
/// re-sent when they can't reach the server (like an optimistic React Query
/// mutation with a persisted retry). The server decides every award; the app
/// only stores what it is told it earned.
class AchievementsRepository {
  AchievementsRepository(
    this._db,
    this._dio, {
    DateTime Function()? clock,
    String Function()? newId,
  }) : _now = clock ?? DateTime.now,
       _newId = newId ?? (() => const Uuid().v4());

  final AppDatabase _db;
  final Dio _dio;
  final DateTime Function() _now;
  final String Function() _newId;

  static String mineCursorKey(int clubId) => 'achievements:$clubId';
  static String checkInsCursorKey(int clubId) => 'checkIns:$clubId';
  static String statsKey(int clubId) => 'stats:$clubId';
  static String memberKey(int clubId, String memberId) =>
      'member:$clubId:$memberId';

  // --- Reads -----------------------------------------------------------

  Stream<List<AchievementDef>> watchDefs(int clubId) =>
      (_db.select(_db.achievementDefs)
            ..where((d) => d.clubId.equals(clubId))
            ..orderBy([(d) => OrderingTerm.asc(d.sortOrder)]))
          .watch();

  Stream<List<MyAchievement>> watchMine(int clubId) =>
      (_db.select(_db.myAchievements)
            ..where((a) => a.clubId.equals(clubId))
            ..orderBy([(a) => OrderingTerm.desc(a.earnedAt)]))
          .watch();

  /// Awards not yet celebrated on any device, oldest first.
  Stream<List<MyAchievement>> watchUncelebrated(int clubId) =>
      (_db.select(_db.myAchievements)
            ..where((a) => a.clubId.equals(clubId) & a.celebratedAt.isNull())
            ..orderBy([(a) => OrderingTerm.asc(a.earnedAt)]))
          .watch();

  Stream<CheckInRow?> watchCheckIn(String sessionId) => (_db.select(
    _db.checkIns,
  )..where((c) => c.sessionId.equals(sessionId))).watchSingleOrNull();

  Stream<List<CheckInRow>> watchCheckIns(int clubId) =>
      (_db.select(_db.checkIns)..where((c) => c.clubId.equals(clubId))).watch();

  Stream<AchievementStats> watchStats(int clubId) =>
      _watchDoc(statsKey(clubId)).map((j) => AchievementStats.fromJson(j));

  Stream<MemberCollection?> watchMemberCollection(
    int clubId,
    String memberId,
  ) =>
      _watchDoc(memberKey(clubId, memberId))
          .map((j) => j == null ? null : MemberCollection.fromJson(j));

  /// Cached runs on or after [sinceDate] (club-local `yyyy-MM-dd`), newest
  /// first: the candidates for "Did you make it?". The runs feed keeps two
  /// weeks of past runs (`RunsRepository.pruneAfterDays`).
  Stream<List<Session>> watchRecentSessions(int clubId, String sinceDate) =>
      (_db.select(_db.sessions)
            ..where(
              (s) =>
                  s.clubId.equals(clubId) &
                  s.localDate.isBiggerOrEqualValue(sinceDate),
            )
            ..orderBy([(s) => OrderingTerm.desc(s.startsAt)]))
          .watch();

  Stream<int> watchPendingClaimCount(int clubId) => (_db.select(
    _db.pendingClaims,
  )..where((p) => p.clubId.equals(clubId))).watch().map((rows) => rows.length);

  Stream<Map<String, Object?>?> _watchDoc(String key) =>
      (_db.select(
        _db.achievementCache,
      )..where((c) => c.key.equals(key))).watchSingleOrNull().map((row) {
        if (row == null) return null;
        try {
          final decoded = jsonDecode(row.bodyJson);
          return decoded is Map ? Map<String, Object?>.from(decoded) : null;
        } on FormatException {
          return null;
        }
      });

  Future<void> _saveDoc(String key, Map<String, Object?> body) => _db
      .into(_db.achievementCache)
      .insertOnConflictUpdate(
        AchievementCacheCompanion.insert(
          key: key,
          bodyJson: jsonEncode(body),
          fetchedAt: _now(),
        ),
      );

  // --- Sync ------------------------------------------------------------

  /// Catalogue, my awards and my check-ins. Throws the first [ApiException].
  Future<void> refresh(int clubId) async {
    await _refreshDefs(clubId);
    await refreshMine(clubId);
    await _refreshCheckIns(clubId);
  }

  Future<String?> _cursor(String key) async => (await (_db.select(
    _db.syncCursors,
  )..where((c) => c.key.equals(key))).getSingleOrNull())?.serverTime;

  Future<void> _saveCursor(String key, Object? serverTime) async {
    if (serverTime is! String) return;
    await _db
        .into(_db.syncCursors)
        .insertOnConflictUpdate(
          SyncCursorsCompanion.insert(key: key, serverTime: serverTime),
        );
  }

  List<Map<String, Object?>> _items(Map<String, Object?> body) => [
    for (final item in (body['items'] as List<Object?>? ?? const []))
      if (item is Map) Map<String, Object?>.from(item),
  ];

  Future<void> _refreshDefs(int clubId) async {
    final body = jsonObject(
      await guardApi(
        () => _dio.get<Object?>('/app/clubs/$clubId/achievements'),
      ),
    );
    final rows = [
      for (final item in _items(body)) achievementDefFromJson(item, clubId),
    ];
    await _db.transaction(() async {
      await (_db.delete(
        _db.achievementDefs,
      )..where((d) => d.clubId.equals(clubId))).go();
      await _db.batch((b) => b.insertAll(_db.achievementDefs, rows));
    });
  }

  /// My awards since the cursor (tombstones remove withdrawn claims) and the
  /// progress counts.
  Future<void> refreshMine(int clubId) async {
    final key = mineCursorKey(clubId);
    final since = await _cursor(key);
    final body = jsonObject(
      await guardApi(
        () => _dio.get<Object?>(
          '/app/clubs/$clubId/achievements/mine',
          queryParameters: {'since': ?since},
        ),
      ),
    );
    await _db.transaction(() async {
      for (final item in _items(body)) {
        final dto = EarnedDto.fromJson(item);
        if (dto.isDeleted) {
          await (_db.delete(
            _db.myAchievements,
          )..where((a) => a.id.equals(dto.id))).go();
        } else {
          await _storeEarned(clubId, dto);
        }
      }
      if (body['stats'] is Map) {
        await _saveDoc(
          statsKey(clubId),
          Map<String, Object?>.from(body['stats']! as Map),
        );
      }
      await _saveCursor(key, body['serverTime']);
    });
  }

  /// Upserts an award. A celebration shown here but not yet reported keeps its
  /// local mark, so the pop-up never comes back.
  Future<void> _storeEarned(int clubId, EarnedDto dto) async {
    final existing = await (_db.select(
      _db.myAchievements,
    )..where((a) => a.id.equals(dto.id))).getSingleOrNull();
    var row = dto.toCompanion(clubId);
    if (dto.celebratedAt == null && existing?.celebratedAt != null) {
      row = row.copyWith(
        celebratedAt: Value(existing!.celebratedAt),
        celebrationSynced: const Value(false),
      );
    }
    await _db.into(_db.myAchievements).insertOnConflictUpdate(row);
  }

  Future<void> _refreshCheckIns(int clubId) async {
    final key = checkInsCursorKey(clubId);
    final since = await _cursor(key);
    final body = jsonObject(
      await guardApi(
        () => _dio.get<Object?>(
          '/app/clubs/$clubId/check-ins',
          queryParameters: {'since': ?since},
        ),
      ),
    );
    await _db.transaction(() async {
      for (final item in _items(body)) {
        final sessionId = item['sessionId'] as String?;
        if (sessionId == null) continue;
        final local = await _checkIn(sessionId);
        if (local != null && local.pending) continue; // ours is newer
        await _storeCheckIn(clubId, item);
      }
      await _saveCursor(key, body['serverTime']);
    });
  }

  Future<CheckInRow?> _checkIn(String sessionId) => (_db.select(
    _db.checkIns,
  )..where((c) => c.sessionId.equals(sessionId))).getSingleOrNull();

  Future<void> _storeCheckIn(int clubId, Map<String, Object?> json) => _db
      .into(_db.checkIns)
      .insertOnConflictUpdate(
        CheckInsCompanion.insert(
          sessionId: json['sessionId']! as String,
          clubId: clubId,
          attended: json['attended'] as bool? ?? false,
          groupId: Value(json['groupId'] as String?),
          led: Value(json['led'] as bool? ?? false),
          thankedLeaderIds: Value(
            [
              for (final id
                  in (json['thankedLeaderIds'] as List<Object?>? ?? const []))
                '$id',
            ].join(','),
          ),
          pending: const Value(false),
          updatedAt:
              DateTime.tryParse(json['updatedAt'] as String? ?? '') ?? _now(),
        ),
      );

  /// Another member's badges, cached for offline. Throws [ApiException].
  Future<void> refreshMember(int clubId, String memberId) async {
    final body = jsonObject(
      await guardApi(
        () => _dio.get<Object?>(
          '/app/clubs/$clubId/members/$memberId/achievements',
        ),
      ),
    );
    await _saveDoc(memberKey(clubId, memberId), body);
  }

  /// Thanks the caller received (online only; it is only shown on their own
  /// achievements page).
  Future<(List<ReceivedThanks>, int)> fetchReceivedThanks(int clubId) async {
    final body = jsonObject(
      await guardApi(() => _dio.get<Object?>('/app/clubs/$clubId/thanks')),
    );
    final items = [for (final i in _items(body)) ReceivedThanks.fromJson(i)];
    return (items, (body['count'] as num?)?.toInt() ?? items.length);
  }

  /// Re-sends unconfirmed check-ins, queued claims and celebration marks.
  /// Stops at the first failure that looks like being offline.
  Future<void> retryPending(int clubId) async {
    final checkIns =
        await (_db.select(_db.checkIns)
              ..where((c) => c.clubId.equals(clubId) & c.pending.equals(true))
              ..orderBy([(c) => OrderingTerm.asc(c.updatedAt)]))
            .get();
    for (final row in checkIns) {
      final result = await _sendCheckIn(row);
      if (result.outcome == WriteOutcome.queued) return;
    }
    final claims =
        await (_db.select(_db.pendingClaims)
              ..where((p) => p.clubId.equals(clubId))
              ..orderBy([(p) => OrderingTerm.asc(p.createdAt)]))
            .get();
    for (final claim in claims) {
      final result = await _sendClaim(
        clubId,
        Map<String, Object?>.from(jsonDecode(claim.bodyJson) as Map),
      );
      if (result.outcome == WriteOutcome.queued) return;
      await (_db.delete(
        _db.pendingClaims,
      )..where((p) => p.id.equals(claim.id))).go();
    }
    await _sendCelebrations(clubId);
  }

  // --- Check-ins -------------------------------------------------------

  /// "Yes, I made it" / "No, I didn't". Stored at once; awards come back from
  /// the server (and are celebrated by the celebration host).
  Future<AchievementWrite> checkIn(
    int clubId,
    String sessionId, {
    required bool attended,
  }) async {
    final existing = await _checkIn(sessionId);
    await _db
        .into(_db.checkIns)
        .insertOnConflictUpdate(
          CheckInsCompanion.insert(
            sessionId: sessionId,
            clubId: clubId,
            attended: attended,
            groupId: Value(existing?.groupId),
            led: Value(existing?.led ?? false),
            thankedLeaderIds: Value(existing?.thankedLeaderIds ?? ''),
            pending: const Value(true),
            updatedAt: _now(),
          ),
        );
    return _sendCheckIn((await _checkIn(sessionId))!, previous: existing);
  }

  Future<AchievementWrite> _sendCheckIn(
    CheckInRow row, {
    CheckInRow? previous,
  }) async {
    try {
      final body = jsonObject(
        await guardApi(
          () => _dio.put<Object?>(
            '/app/clubs/${row.clubId}/sessions/${row.sessionId}/check-in',
            data: {'attended': row.attended},
          ),
        ),
      );
      final awarded = [
        for (final a in (body['awarded'] as List<Object?>? ?? const []))
          if (a is Map) EarnedDto.fromJson(Map<String, Object?>.from(a)),
      ];
      await _db.transaction(() async {
        final current = await _checkIn(row.sessionId);
        // Changed again while this was in flight: the newer answer goes next.
        if (current == null || current.attended == row.attended) {
          final checkIn = body['checkIn'];
          if (checkIn is Map) {
            await _storeCheckIn(row.clubId, Map<String, Object?>.from(checkIn));
          }
        }
        for (final a in awarded) {
          await _storeEarned(row.clubId, a);
        }
      });
      if (awarded.isNotEmpty || row.attended) {
        try {
          await refreshMine(row.clubId); // the counts behind the progress bars
        } on ApiException {
          // Next refresh.
        }
      }
      return AchievementWrite(WriteOutcome.saved, awarded: awarded);
    } on ApiException catch (e) {
      if (e.isSessionExpired) rethrow;
      if (_transient(e)) return AchievementWrite(WriteOutcome.queued, error: e);
      // Refused (too late, cancelled...): back to what we had before.
      if (previous == null) {
        await (_db.delete(
          _db.checkIns,
        )..where((c) => c.sessionId.equals(row.sessionId))).go();
      } else {
        await _db.into(_db.checkIns).insertOnConflictUpdate(previous);
      }
      return AchievementWrite(WriteOutcome.rejected, error: e);
    }
  }

  static bool _transient(ApiException e) {
    final status = e.statusCode;
    return e.isNetworkError ||
        status == null ||
        status >= 500 ||
        status == 408 ||
        status == 429;
  }

  // --- Thanks ----------------------------------------------------------

  /// Thanks a leader of a run the member made it to. Online only: it is a
  /// message to a person, so it should not arrive days later. Throws
  /// [ApiException].
  Future<void> thank(
    int clubId,
    String sessionId,
    String leaderMemberId, {
    String? message,
  }) async {
    final text = message?.trim() ?? '';
    await guardApi(
      () => _dio.post<Object?>(
        '/app/clubs/$clubId/sessions/$sessionId/thanks',
        data: {
          'leaderMemberId': leaderMemberId,
          if (text.isNotEmpty) 'message': text,
        },
      ),
    );
    final row = await _checkIn(sessionId);
    if (row != null) {
      final ids = {
        ...row.thankedLeaderIds.split(',').where((s) => s.isNotEmpty),
        leaderMemberId,
      };
      await (_db.update(_db.checkIns)
            ..where((c) => c.sessionId.equals(sessionId)))
          .write(CheckInsCompanion(thankedLeaderIds: Value(ids.join(','))));
    }
  }

  // --- Claims ----------------------------------------------------------

  /// Claims one or more achievements (D145). Offline, it is kept and sent
  /// later ([WriteOutcome.queued]).
  Future<AchievementWrite> claim(
    int clubId, {
    required List<String> achievementIds,
    String? eventName,
    String? eventDate,
    int? finishTimeS,
    String? resultsUrl,
    String? notes,
  }) async {
    String? clean(String? s) => s == null || s.trim().isEmpty ? null : s.trim();
    final body = <String, Object?>{
      'id': _newId(),
      'achievementIds': achievementIds,
      'eventName': ?clean(eventName),
      'eventDate': ?eventDate,
      'finishTimeS': ?finishTimeS,
      'resultsUrl': ?clean(resultsUrl),
      'notes': ?clean(notes),
    };
    final result = await _sendClaim(clubId, body);
    if (result.outcome == WriteOutcome.queued) {
      await _db
          .into(_db.pendingClaims)
          .insert(
            PendingClaimsCompanion.insert(
              id: body['id']! as String,
              clubId: clubId,
              bodyJson: jsonEncode(body),
              createdAt: _now(),
            ),
          );
    }
    return result;
  }

  Future<AchievementWrite> _sendClaim(
    int clubId,
    Map<String, Object?> body,
  ) async {
    try {
      final response = jsonObject(
        await guardApi(
          () => _dio.post<Object?>(
            '/app/clubs/$clubId/achievements/mine',
            data: body,
          ),
        ),
      );
      final items = [for (final i in _items(response)) EarnedDto.fromJson(i)];
      await _db.transaction(() async {
        for (final item in items) {
          await _storeEarned(clubId, item);
        }
      });
      try {
        await refreshMine(clubId);
      } on ApiException {
        // Next refresh.
      }
      return AchievementWrite(
        WriteOutcome.saved,
        awarded: items,
        already: [
          for (final c in (response['already'] as List<Object?>? ?? const []))
            '$c',
        ],
      );
    } on ApiException catch (e) {
      if (e.isSessionExpired) rethrow;
      if (_transient(e)) return AchievementWrite(WriteOutcome.queued, error: e);
      return AchievementWrite(WriteOutcome.rejected, error: e);
    }
  }

  /// Withdraws a badge the member claimed. Online only. Throws [ApiException].
  Future<void> withdraw(int clubId, String id) async {
    await guardApi(
      () => _dio.delete<Object?>('/app/clubs/$clubId/achievements/mine/$id'),
    );
    await (_db.delete(_db.myAchievements)..where((a) => a.id.equals(id))).go();
    try {
      await refreshMine(clubId);
    } on ApiException {
      // Next refresh.
    }
  }

  // --- Celebrations ----------------------------------------------------

  /// Marks awards as shown here at once (the pop-up never repeats on this
  /// phone), then tells the server so other devices skip them too.
  Future<void> markCelebrated(int clubId, List<String> ids) async {
    if (ids.isEmpty) return;
    await (_db.update(_db.myAchievements)..where((a) => a.id.isIn(ids))).write(
      MyAchievementsCompanion(
        celebratedAt: Value(_now()),
        celebrationSynced: const Value(false),
      ),
    );
    try {
      await _sendCelebrations(clubId);
    } on ApiException {
      // Retried with the other pending writes.
    }
  }

  Future<void> _sendCelebrations(int clubId) async {
    final rows =
        await (_db.select(_db.myAchievements)..where(
              (a) =>
                  a.clubId.equals(clubId) &
                  a.celebratedAt.isNotNull() &
                  a.celebrationSynced.equals(false),
            ))
            .get();
    if (rows.isEmpty) return;
    final ids = [for (final r in rows) r.id];
    await guardApi(
      () => _dio.post<Object?>(
        '/app/clubs/$clubId/achievements/mine/celebrated',
        data: {'ids': ids},
      ),
    );
    await (_db.update(_db.myAchievements)..where((a) => a.id.isIn(ids))).write(
      const MyAchievementsCompanion(celebrationSynced: Value(true)),
    );
  }
}

final achievementsRepositoryProvider = Provider<AchievementsRepository>(
  (ref) => AchievementsRepository(
    ref.watch(appDatabaseProvider),
    ref.watch(apiClientProvider),
  ),
);
