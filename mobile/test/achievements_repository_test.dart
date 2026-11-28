import 'dart:convert';

import 'package:bpj/core/db/app_database.dart';
import 'package:bpj/features/achievements/data/achievements_repository.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_api.dart';
import 'support/fake_api_achievements.dart';
import 'support/fake_api_phase4.dart';

/// D143-D148: check-ins, claims and celebration marks land locally first and
/// survive being offline; the server decides every award.
void main() {
  late AppDatabase db;
  late FakeAdapter adapter;
  late AchievementsRepository repo;

  const putCheckIn = 'PUT /app/clubs/1/sessions/a/check-in';
  const getMine = 'GET /app/clubs/1/achievements/mine';
  const postMine = 'POST /app/clubs/1/achievements/mine';
  const postCelebrated = 'POST /app/clubs/1/achievements/mine/celebrated';
  const getDefs = 'GET /app/clubs/1/achievements';
  const getCheckIns = 'GET /app/clubs/1/check-ins';

  setUp(() async {
    db = memoryDb();
    await seedSession(db, 'a');
  });
  tearDown(() => db.close());

  void setup(Map<String, Object> routes) {
    adapter = FakeAdapter(routes);
    repo = AchievementsRepository(
      db,
      fakeDio(adapter),
      clock: () => DateTime.utc(2026, 10, 12, 20),
      newId: () => 'claim-1',
    );
  }

  Future<CheckInRow?> checkIn() => db.select(db.checkIns).getSingleOrNull();
  Future<List<MyAchievement>> mine() => db.select(db.myAchievements).get();

  group('check-in', () {
    test('saved: stores the answer and the awards to celebrate', () async {
      setup({
        putCheckIn: FakeResponse(200, {
          'checkIn': checkInJson('a'),
          'awarded': [earnedJson('e1', 'first_session')],
        }),
        getMine: FakeResponse(
          200,
          mineJson([
            earnedJson('e1', 'first_session'),
          ], stats: statsJson(attended: 1)),
        ),
      });

      final result = await repo.checkIn(1, 'a', attended: true);

      expect(result.outcome, WriteOutcome.saved);
      expect([for (final a in result.awarded) a.id], ['e1']);
      final row = (await checkIn())!;
      expect((row.attended, row.pending), (true, false));
      expect((await adapter.requests.first.data) as Map, {'attended': true});
      final awards = await mine();
      expect(awards.single.celebratedAt, isNull);
      final stats = await repo.watchStats(1).first;
      expect(stats.sessionsAttended, 1);
    });

    test('offline: kept as pending and sent by retryPending', () async {
      setup({});
      final result = await repo.checkIn(1, 'a', attended: true);
      expect(result.outcome, WriteOutcome.queued);
      expect((await checkIn())!.pending, true);

      adapter.routes[putCheckIn] = FakeResponse(200, {
        'checkIn': checkInJson('a'),
        'awarded': <Object>[],
      });
      adapter.routes[getMine] = FakeResponse(200, mineJson([]));
      await repo.retryPending(1);
      expect((await checkIn())!.pending, false);
    });

    test('refused: the earlier answer comes back', () async {
      setup({
        putCheckIn: FakeResponse(409, {
          'error': 'check_in_closed',
          'message': 'Too long ago',
        }),
      });
      final result = await repo.checkIn(1, 'a', attended: false);
      expect(result.outcome, WriteOutcome.rejected);
      expect(result.error!.code, 'check_in_closed');
      expect(await checkIn(), isNull);
    });
  });

  group('refresh', () {
    test('replaces the catalogue, syncs awards and check-ins', () async {
      setup({
        getDefs: FakeResponse(200, {
          'items': [
            defJson('d1', count: 1),
            defJson(
              'd2',
              name: 'First marathon',
              rule: 'claim',
              claimable: true,
              requires: ['eventName'],
            ),
          ],
          'serverTime': '2026-10-12T20:00:00.000Z',
        }),
        getMine: FakeResponse(200, mineJson([earnedJson('e1', 'd1')])),
        getCheckIns: FakeResponse(200, {
          'items': [
            checkInJson('a', thanked: ['l1', 'l2']),
          ],
          'serverTime': '2026-10-12T20:00:00.000Z',
        }),
      });

      await repo.refresh(1);

      final defs = await repo.watchDefs(1).first;
      expect([for (final d in defs) d.id], ['d1', 'd2']);
      expect(defs.last.requires, 'eventName');
      expect(defs.first.target, 1);
      expect((await mine()).single.id, 'e1');
      expect((await checkIn())!.thankedLeaderIds, 'l1,l2');
    });

    test('a tombstone removes a withdrawn claim', () async {
      setup({
        getMine: FakeResponse(200, mineJson([earnedJson('e1', 'd1')])),
      });
      await repo.refreshMine(1);
      adapter.routes[getMine] = FakeResponse(
        200,
        mineJson([
          earnedJson('e1', 'd1', deletedAt: '2026-10-12T21:00:00.000Z'),
        ]),
      );
      await repo.refreshMine(1);
      expect(await mine(), isEmpty);
      expect(
        adapter.requests.last.queryParameters['since'],
        '2026-10-12T20:00:00.000Z',
      );
    });
  });

  group('celebrations', () {
    test('marked here at once and reported to the server', () async {
      setup({
        getMine: FakeResponse(200, mineJson([earnedJson('e1', 'd1')])),
        postCelebrated: const FakeResponse(204),
      });
      await repo.refreshMine(1);

      await repo.markCelebrated(1, ['e1']);

      final row = (await mine()).single;
      expect(row.celebratedAt, isNotNull);
      expect(row.celebrationSynced, true);
      expect(adapter.requests.last.data, {
        'ids': ['e1'],
      });
    });

    test('offline: never shown again, even after a refresh', () async {
      setup({
        getMine: FakeResponse(200, mineJson([earnedJson('e1', 'd1')])),
      });
      await repo.refreshMine(1);
      await repo.markCelebrated(1, ['e1']); // no route: offline

      await repo.refreshMine(1); // the server still says not celebrated
      var row = (await mine()).single;
      expect(row.celebratedAt, isNotNull);
      expect(row.celebrationSynced, false);
      expect(await repo.watchUncelebrated(1).first, isEmpty);

      adapter.routes[postCelebrated] = const FakeResponse(204);
      await repo.retryPending(1);
      row = (await mine()).single;
      expect(row.celebrationSynced, true);
    });
  });

  group('claims', () {
    test('saved: stores every award, including ones it unlocked', () async {
      setup({
        postMine: FakeResponse(201, {
          'items': [
            earnedJson(
              'e1',
              'parkrun_new',
              source: 'member',
              eventName: 'Malvern parkrun',
            ),
            earnedJson('e2', 'parkrun_tourist_5'),
          ],
          'already': <String>[],
        }),
        getMine: FakeResponse(200, mineJson([])),
      });

      final result = await repo.claim(
        1,
        achievementIds: ['d1'],
        eventName: ' Malvern parkrun ',
        finishTimeS: 1500,
        resultsUrl: '',
      );

      expect(result.outcome, WriteOutcome.saved);
      expect(result.awarded.length, 2);
      final body = adapter.requests.first.data as Map;
      expect(body, {
        'id': 'claim-1',
        'achievementIds': ['d1'],
        'eventName': 'Malvern parkrun',
        'finishTimeS': 1500,
      });
    });

    test('offline: queued and sent later with the same id', () async {
      setup({});
      final result = await repo.claim(1, achievementIds: ['d1']);
      expect(result.outcome, WriteOutcome.queued);
      expect(await repo.watchPendingClaimCount(1).first, 1);

      adapter.routes[postMine] = FakeResponse(201, {
        'items': [earnedJson('e1', 'd1', source: 'member')],
        'already': <String>[],
      });
      adapter.routes[getMine] = FakeResponse(
        200,
        mineJson([earnedJson('e1', 'd1')]),
      );
      await repo.retryPending(1);

      expect(await repo.watchPendingClaimCount(1).first, 0);
      final sentBody = adapter.requests
          .where(
            (r) => r.method == 'POST' && r.path.endsWith('/achievements/mine'),
          )
          .last
          .data;
      expect((jsonDecode(jsonEncode(sentBody)) as Map)['id'], 'claim-1');
      expect((await mine()).single.id, 'e1');
    });
  });
}
