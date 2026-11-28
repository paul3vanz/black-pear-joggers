import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/auth/accounts_controller.dart';
import '../../../core/auth/session_expiry.dart';
import '../../../core/db/app_database.dart';
import '../../../core/ui/offline_banner.dart';
import '../../../core/util/clock.dart';
import '../../membership/ui/membership_providers.dart';
import '../data/achievement_dtos.dart';
import '../data/achievements_repository.dart';
import '../logic/check_in_rules.dart';
import 'achievement_badge.dart';
import 'achievements_providers.dart';
import 'badge_grid.dart';

/// `/profile/achievements`: the member's badge collection (D147). Earned
/// badges in colour, the rest greyed with how to earn them, the next run
/// milestone, thank-yous received for leading, and "Add an achievement".
class MyAchievementsScreen extends ConsumerStatefulWidget {
  const MyAchievementsScreen({super.key});

  @override
  ConsumerState<MyAchievementsScreen> createState() =>
      _MyAchievementsScreenState();
}

class _MyAchievementsScreenState extends ConsumerState<MyAchievementsScreen> {
  bool _refreshing = false;
  bool _refreshFailed = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => unawaited(_refresh()));
  }

  Future<void> _refresh() async {
    final clubId = ref.read(activeClubIdProvider);
    final repo = ref.read(achievementsRepositoryProvider);
    final sub = ref.read(activeSubProvider);
    final handleExpiry = ref.read(sessionExpiryHandlerProvider);
    setState(() => _refreshing = true);
    var failed = false;
    try {
      await repo.retryPending(clubId);
      await repo.refresh(clubId);
    } on Object catch (e) {
      failed = true;
      if (sub != null) await handleExpiry(sub, e);
    }
    ref.invalidate(receivedThanksProvider(clubId));
    if (mounted) {
      setState(() {
        _refreshing = false;
        _refreshFailed = failed;
      });
    }
  }

  Future<void> _withdraw(MyAchievement award) async {
    final messenger = ScaffoldMessenger.of(context);
    try {
      await ref
          .read(achievementsRepositoryProvider)
          .withdraw(ref.read(activeClubIdProvider), award.id);
      messenger.showSnackBar(const SnackBar(content: Text('Badge removed')));
    } on ApiException catch (e) {
      messenger.showSnackBar(
        SnackBar(
          content: Text(
            e.isNetworkError ? 'You need a connection to do that.' : e.message,
          ),
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final clubId = ref.watch(activeClubIdProvider);
    final defs = ref.watch(achievementDefsProvider(clubId));
    final mine = ref.watch(myAchievementsProvider(clubId)).value ?? const [];
    final stats =
        ref.watch(achievementStatsProvider(clubId)).value ??
        const AchievementStats();
    final pending = ref.watch(pendingClaimCountProvider(clubId)).value ?? 0;
    final theme = Theme.of(context);
    final defList = defs.value ?? const <AchievementDef>[];
    final entries = badgeEntries(defList, mine, includeUnearned: true);
    final year = ref.watch(nowProvider).year;
    final milestone = nextMilestone(
      defList,
      earnedIds(mine, year: year),
      attended: stats.sessionsAttended,
      thisYear: stats.sessionsThisYear,
      led: stats.sessionsLed,
    );
    final earnedCount = entries.where((e) => e.awards.isNotEmpty).length;

    return Scaffold(
      appBar: AppBar(title: const Text('My achievements')),
      floatingActionButton: FloatingActionButton.extended(
        key: const ValueKey('addAchievement'),
        onPressed: () => unawaited(context.push('/profile/achievements/add')),
        icon: const Icon(Icons.add),
        label: const Text('Add an achievement'),
      ),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: _refresh,
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 96),
            children: [
              if (_refreshing && defList.isEmpty)
                const LinearProgressIndicator(),
              if (_refreshFailed && !_refreshing)
                Padding(
                  padding: const EdgeInsets.only(bottom: 8),
                  child: OfflineBanner(
                    defList.isEmpty
                        ? "Offline — achievements couldn't be loaded"
                        : 'Offline — showing saved achievements',
                  ),
                ),
              if (pending > 0)
                Card(
                  child: ListTile(
                    leading: const Icon(Icons.cloud_upload_outlined),
                    title: Text(
                      pending == 1
                          ? '1 achievement waiting to be sent'
                          : '$pending achievements waiting to be sent',
                    ),
                    subtitle: const Text(
                      "It's saved and will be added when you're back online.",
                    ),
                  ),
                ),
              _StatsRow(stats: stats, earned: earnedCount),
              if (milestone != null) _MilestoneCard(milestone: milestone),
              if (defList.isEmpty && !_refreshing && !_refreshFailed)
                const Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    'No achievements yet. Pull down to refresh.',
                    textAlign: TextAlign.center,
                  ),
                ),
              for (final category in achievementCategories)
                if (entries.any((e) => e.def.category == category)) ...[
                  Padding(
                    padding: const EdgeInsets.fromLTRB(4, 20, 4, 4),
                    child: Text(
                      categoryLabel(category),
                      style: theme.textTheme.titleSmall?.copyWith(
                        color: theme.colorScheme.primary,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ),
                  BadgeGrid(
                    entries: [
                      for (final e in entries)
                        if (e.def.category == category) e,
                    ],
                    onWithdraw: _withdraw,
                  ),
                ],
              if (stats.thanksReceived > 0) _ThanksSection(clubId: clubId),
            ],
          ),
        ),
      ),
    );
  }
}

class _StatsRow extends StatelessWidget {
  const _StatsRow({required this.stats, required this.earned});

  final AchievementStats stats;
  final int earned;

  @override
  Widget build(BuildContext context) {
    final tiles = [
      ('Badges', earned),
      ('Club runs', stats.sessionsAttended),
      ('This year', stats.sessionsThisYear),
      if (stats.sessionsLed > 0) ('Led', stats.sessionsLed),
    ];
    final theme = Theme.of(context);
    return Card(
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 12),
        child: Row(
          children: [
            for (final (label, value) in tiles)
              Expanded(
                child: Semantics(
                  label: '$label: $value',
                  excludeSemantics: true,
                  child: Column(
                    children: [
                      Text(
                        '$value',
                        style: theme.textTheme.headlineSmall?.copyWith(
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      Text(
                        label,
                        style: theme.textTheme.labelMedium?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class _MilestoneCard extends StatelessWidget {
  const _MilestoneCard({required this.milestone});

  final Milestone milestone;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final def = milestone.def;
    final left = milestone.target - milestone.current;
    final noun = def.rule == 'led_sessions' ? 'run to lead' : 'run';
    return Card(
      key: const ValueKey('milestone'),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Row(
          children: [
            AchievementBadge(
              category: def.category,
              badge: def.badge,
              level: def.level,
              earned: false,
              size: 56,
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    '$left more ${left == 1 ? noun : '${noun}s'} to '
                    '${def.name.toLowerCase()}',
                    style: theme.textTheme.titleSmall,
                  ),
                  const SizedBox(height: 8),
                  LinearProgressIndicator(
                    value: milestone.current / milestone.target,
                    minHeight: 8,
                    borderRadius: BorderRadius.circular(4),
                    color: badgeOrange,
                    semanticsLabel: def.name,
                    semanticsValue:
                        '${milestone.current} of ${milestone.target}',
                  ),
                  const SizedBox(height: 4),
                  Text(
                    '${milestone.current} of ${milestone.target}',
                    style: theme.textTheme.labelSmall,
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Thank-yous for leading, with the notes only this member sees (D146).
class _ThanksSection extends ConsumerWidget {
  const _ThanksSection({required this.clubId});

  final int clubId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final thanks = ref.watch(receivedThanksProvider(clubId));
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(4, 20, 4, 4),
          child: Text(
            'Thank-yous for leading',
            style: theme.textTheme.titleSmall?.copyWith(
              color: theme.colorScheme.primary,
              fontWeight: FontWeight.w700,
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 4),
          child: Text(
            'Only you see the notes. Other members see how many thanks you '
            'have had.',
            style: theme.textTheme.bodySmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
        ),
        thanks.when(
          loading: () => const Padding(
            padding: EdgeInsets.all(16),
            child: Center(child: CircularProgressIndicator()),
          ),
          error: (_, _) => const Padding(
            padding: EdgeInsets.all(16),
            child: Text('Connect to see your thank-you notes.'),
          ),
          data: (data) => Column(
            children: [
              for (final t in data.$1.take(20))
                ListTile(
                  contentPadding: const EdgeInsets.symmetric(horizontal: 4),
                  leading: const Icon(Icons.favorite, color: badgeOrange),
                  title: Text(t.message ?? 'Thanks for leading!'),
                  subtitle: Text([t.fromName, ?t.sessionTitle].join(' · ')),
                ),
            ],
          ),
        ),
      ],
    );
  }
}
