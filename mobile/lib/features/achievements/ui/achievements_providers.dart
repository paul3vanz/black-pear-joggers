import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/db/app_database.dart';
import '../data/achievement_dtos.dart';
import '../data/achievements_repository.dart';

// Hand-written (not @riverpod): riverpod_generator can't see Drift's row types.

final achievementDefsProvider =
    StreamProvider.family<List<AchievementDef>, int>(
      (ref, clubId) =>
          ref.watch(achievementsRepositoryProvider).watchDefs(clubId),
    );

final myAchievementsProvider = StreamProvider.family<List<MyAchievement>, int>(
  (ref, clubId) => ref.watch(achievementsRepositoryProvider).watchMine(clubId),
);

final uncelebratedProvider = StreamProvider.family<List<MyAchievement>, int>(
  (ref, clubId) =>
      ref.watch(achievementsRepositoryProvider).watchUncelebrated(clubId),
);

final achievementStatsProvider = StreamProvider.family<AchievementStats, int>(
  (ref, clubId) => ref.watch(achievementsRepositoryProvider).watchStats(clubId),
);

final checkInProvider = StreamProvider.family<CheckInRow?, String>(
  (ref, sessionId) =>
      ref.watch(achievementsRepositoryProvider).watchCheckIn(sessionId),
);

final checkInsProvider = StreamProvider.family<List<CheckInRow>, int>(
  (ref, clubId) =>
      ref.watch(achievementsRepositoryProvider).watchCheckIns(clubId),
);

final pendingClaimCountProvider = StreamProvider.family<int, int>(
  (ref, clubId) =>
      ref.watch(achievementsRepositoryProvider).watchPendingClaimCount(clubId),
);

typedef MemberKey = ({int clubId, String memberId});

final memberCollectionProvider =
    StreamProvider.family<MemberCollection?, MemberKey>(
      (ref, key) => ref
          .watch(achievementsRepositoryProvider)
          .watchMemberCollection(key.clubId, key.memberId),
    );

/// Thanks received for leading: online, refetched when the page reopens.
final receivedThanksProvider = FutureProvider.autoDispose
    .family<(List<ReceivedThanks>, int), int>(
      (ref, clubId) =>
          ref.watch(achievementsRepositoryProvider).fetchReceivedThanks(clubId),
    );

/// While above zero the celebration pop-up waits (e.g. the thank-your-leader
/// sheet is open), so two things never compete for the screen.
class CelebrationPause extends Notifier<int> {
  @override
  int build() => 0;

  void hold() => state++;

  void release() => state = state > 0 ? state - 1 : 0;
}

final celebrationPauseProvider = NotifierProvider<CelebrationPause, int>(
  CelebrationPause.new,
);
