import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/db/app_database.dart';

import '../../membership/ui/membership_providers.dart';
import 'achievement_badge.dart';
import 'achievements_providers.dart';

/// The Profile tab's way in to My achievements (D147), showing the latest
/// badge and how many have been earned.
class MyAchievementsTile extends ConsumerWidget {
  const MyAchievementsTile({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final clubId = ref.watch(activeClubIdProvider);
    final mine = ref.watch(myAchievementsProvider(clubId)).value ?? const [];
    final defs = {
      for (final d
          in ref.watch(achievementDefsProvider(clubId)).value ??
              const <AchievementDef>[])
        d.id: d,
    };
    final latest = mine.isEmpty ? null : defs[mine.first.achievementId];
    final count = {for (final a in mine) a.achievementId}.length;
    return Card(
      child: ListTile(
        key: const ValueKey('myAchievementsTile'),
        contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
        leading: AchievementBadge(
          category: latest?.category ?? 'participation',
          badge: latest?.badge ?? 'shoe',
          level: latest?.level,
          earned: latest != null,
          size: 44,
        ),
        title: const Text(
          'My achievements',
          style: TextStyle(fontWeight: FontWeight.w700),
        ),
        subtitle: Text(
          count == 0
              ? 'Badges for club runs, races and helping out'
              : '$count badge${count == 1 ? '' : 's'}'
                    '${latest == null ? '' : ' · latest: ${latest.name}'}',
        ),
        trailing: const Icon(Icons.chevron_right),
        onTap: () => context.push('/profile/achievements'),
      ),
    );
  }
}
