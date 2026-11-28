import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/api/api_exception.dart';
import '../../membership/ui/membership_providers.dart';
import '../data/achievements_repository.dart';
import 'achievements_providers.dart';
import 'badge_grid.dart';

/// "Badges" on a member's profile page (D147). Another member's collection
/// comes from the server and is cached for offline; your own reads your
/// collection and links to My achievements. Only earned badges show here.
class MemberBadgesSection extends ConsumerStatefulWidget {
  const MemberBadgesSection({
    super.key,
    required this.memberId,
    required this.isYou,
    required this.firstName,
  });

  final String memberId;
  final bool isYou;
  final String firstName;

  @override
  ConsumerState<MemberBadgesSection> createState() =>
      _MemberBadgesSectionState();
}

class _MemberBadgesSectionState extends ConsumerState<MemberBadgesSection> {
  @override
  void initState() {
    super.initState();
    if (!widget.isYou) {
      WidgetsBinding.instance.addPostFrameCallback((_) => unawaited(_load()));
    }
  }

  Future<void> _load() async {
    try {
      await ref
          .read(achievementsRepositoryProvider)
          .refreshMember(ref.read(activeClubIdProvider), widget.memberId);
    } on ApiException {
      // Offline: the cached copy, if any, stays.
    }
  }

  @override
  Widget build(BuildContext context) {
    final clubId = ref.watch(activeClubIdProvider);
    final theme = Theme.of(context);
    final defs = ref.watch(achievementDefsProvider(clubId)).value ?? const [];
    final List<BadgeEntry> entries;
    var thanks = 0;
    var runs = 0;
    if (widget.isYou) {
      final mine = ref.watch(myAchievementsProvider(clubId)).value ?? const [];
      final stats = ref.watch(achievementStatsProvider(clubId)).value;
      entries = badgeEntries(defs, mine, includeUnearned: false);
      thanks = stats?.thanksReceived ?? 0;
      runs = stats?.sessionsAttended ?? 0;
    } else {
      final collection = ref
          .watch(
            memberCollectionProvider((
              clubId: clubId,
              memberId: widget.memberId,
            )),
          )
          .value;
      if (collection == null) {
        // Not loaded yet (or offline and never loaded): the section simply
        // appears when it arrives, rather than a spinner under the profile.
        return const SizedBox.shrink();
      }
      entries = badgeEntries(defs, [
        for (final i in collection.items) i.toRow(clubId),
      ], includeUnearned: false);
      thanks = collection.stats.thanksReceived;
      runs = collection.stats.sessionsAttended;
    }

    final facts = [
      if (runs > 0) '$runs club run${runs == 1 ? '' : 's'}',
      if (thanks > 0)
        'thanked ${thanks == 1 ? 'once' : '$thanks times'} for leading',
    ];

    return Padding(
      padding: const EdgeInsets.only(top: 24),
      child: Column(
        key: const ValueKey('memberBadges'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  'Badges',
                  style: theme.textTheme.titleSmall?.copyWith(
                    color: theme.colorScheme.primary,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              if (widget.isYou)
                TextButton(
                  onPressed: () =>
                      unawaited(context.push('/profile/achievements')),
                  child: const Text('See all'),
                ),
            ],
          ),
          if (facts.isNotEmpty)
            Text(
              '${facts.first[0].toUpperCase()}${facts.join(', ').substring(1)}',
              style: theme.textTheme.bodyMedium?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
          if (entries.isEmpty)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(
                widget.isYou
                    ? 'No badges yet. Say "Yes, I made it!" after a club run, '
                          'or add a milestone yourself.'
                    : "${widget.firstName} hasn't earned any badges yet.",
                style: theme.textTheme.bodyMedium,
              ),
            )
          else
            BadgeGrid(entries: entries, isMine: widget.isYou),
        ],
      ),
    );
  }
}
