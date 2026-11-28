import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../../core/db/app_database.dart';
import '../../../core/util/open_link.dart';
import '../../runs/ui/run_format.dart' show parseLocalDate;
import '../data/achievement_dtos.dart';
import 'achievement_badge.dart';

/// One achievement in a collection: its definition and the member's awards of
/// it (empty when not earned yet; several for repeatable ones like PBs).
typedef BadgeEntry = ({AchievementDef def, List<MyAchievement> awards});

/// Groups awards under their definitions. [includeUnearned] adds the club's
/// other active achievements greyed out (your own collection); inactive ones
/// only appear once earned.
List<BadgeEntry> badgeEntries(
  List<AchievementDef> defs,
  List<MyAchievement> awards, {
  required bool includeUnearned,
}) {
  final byDef = <String, List<MyAchievement>>{};
  for (final a in awards) {
    (byDef[a.achievementId] ??= []).add(a);
  }
  return [
    for (final d in defs)
      if ((byDef[d.id]?.isNotEmpty ?? false) || (includeUnearned && d.active))
        (
          def: d,
          awards: [...?byDef[d.id]]
            ..sort((a, b) => b.earnedAt.compareTo(a.earnedAt)),
        ),
  ];
}

final _dateFormat = DateFormat('d MMM yyyy');

String earnedOn(DateTime d) => _dateFormat.format(d.toLocal());

/// A responsive grid of badge tiles: three across on a phone, more on wider
/// screens.
class BadgeGrid extends StatelessWidget {
  const BadgeGrid({
    super.key,
    required this.entries,
    this.isMine = true,
    this.onWithdraw,
  });

  final List<BadgeEntry> entries;
  final bool isMine;

  /// Removes a claim the member made themselves (own collection only).
  final Future<void> Function(MyAchievement award)? onWithdraw;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, constraints) {
      final columns = (constraints.maxWidth / 118).floor().clamp(3, 6);
      final width = constraints.maxWidth / columns;
      return Wrap(
        children: [
          for (final e in entries)
            SizedBox(
              width: width,
              child: BadgeTile(
                entry: e,
                isMine: isMine,
                onWithdraw: onWithdraw,
              ),
            ),
        ],
      );
    },
  );
}

class BadgeTile extends StatelessWidget {
  const BadgeTile({
    super.key,
    required this.entry,
    this.isMine = true,
    this.onWithdraw,
  });

  final BadgeEntry entry;
  final bool isMine;
  final Future<void> Function(MyAchievement award)? onWithdraw;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final def = entry.def;
    final earned = entry.awards.isNotEmpty;
    final times = entry.awards.length;
    final caption = !earned
        ? 'Not yet'
        : times > 1
        ? '×$times'
        : earnedOn(entry.awards.first.earnedAt);
    return Semantics(
      button: true,
      label:
          '${def.name}. ${earned ? 'Earned${times > 1 ? ' $times times' : ' $caption'}' : 'Not earned yet'}',
      excludeSemantics: true,
      child: InkWell(
        borderRadius: BorderRadius.circular(12),
        onTap: () => showBadgeDetail(
          context,
          entry: entry,
          isMine: isMine,
          onWithdraw: onWithdraw,
        ),
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 4),
          child: Column(
            children: [
              AchievementBadge(
                category: def.category,
                badge: def.badge,
                level: def.level,
                earned: earned,
                size: 72,
              ),
              const SizedBox(height: 6),
              Text(
                def.name,
                textAlign: TextAlign.center,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: theme.textTheme.labelLarge?.copyWith(
                  color: earned ? null : theme.colorScheme.onSurfaceVariant,
                ),
              ),
              Text(
                caption,
                style: theme.textTheme.labelSmall?.copyWith(
                  color: theme.colorScheme.onSurfaceVariant,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// How a not-yet-earned achievement is earned, in plain words.
String howToEarn(AchievementDef def) => switch (def.rule) {
  'attended_sessions' || 'attended_sessions_year' =>
    'Earned automatically: tap "Yes, I made it!" after each club run.',
  'led_sessions' =>
    'Earned automatically when you lead a group and say you made it.',
  'claims_count' =>
    'Earned automatically as you add the achievements it counts.',
  _ => 'Add it yourself when you have done it.',
};

Future<void> showBadgeDetail(
  BuildContext context, {
  required BadgeEntry entry,
  bool isMine = true,
  Future<void> Function(MyAchievement award)? onWithdraw,
}) => showModalBottomSheet<void>(
  context: context,
  isScrollControlled: true,
  showDragHandle: true,
  useSafeArea: true,
  builder: (_) =>
      _BadgeDetail(entry: entry, isMine: isMine, onWithdraw: onWithdraw),
);

class _BadgeDetail extends ConsumerWidget {
  const _BadgeDetail({
    required this.entry,
    required this.isMine,
    this.onWithdraw,
  });

  final BadgeEntry entry;
  final bool isMine;
  final Future<void> Function(MyAchievement award)? onWithdraw;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final def = entry.def;
    final earned = entry.awards.isNotEmpty;
    return DraggableScrollableSheet(
      expand: false,
      initialChildSize: 0.6,
      maxChildSize: 0.95,
      builder: (context, controller) => ListView(
        controller: controller,
        padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
        children: [
          Center(
            child: AchievementBadge(
              category: def.category,
              badge: def.badge,
              level: def.level,
              earned: earned,
              size: 120,
            ),
          ),
          const SizedBox(height: 12),
          Text(
            def.name,
            textAlign: TextAlign.center,
            style: theme.textTheme.headlineSmall?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            def.description,
            textAlign: TextAlign.center,
            style: theme.textTheme.bodyLarge,
          ),
          const SizedBox(height: 4),
          Text(
            categoryLabel(def.category),
            textAlign: TextAlign.center,
            style: theme.textTheme.labelMedium?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: 16),
          if (!earned)
            Text(
              isMine ? howToEarn(def) : 'Not earned yet.',
              textAlign: TextAlign.center,
              style: theme.textTheme.bodyMedium,
            ),
          // Claimable and not held (or repeatable): straight to the form.
          if (isMine &&
              def.claimable &&
              def.active &&
              (!earned || def.repeat != 'once'))
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: FilledButton.icon(
                key: const ValueKey('badgeClaim'),
                style: FilledButton.styleFrom(minimumSize: const Size(0, 48)),
                onPressed: () {
                  Navigator.of(context).pop();
                  unawaited(
                    GoRouter.of(context)
                        .push('/profile/achievements/add?code=${def.code}'),
                  );
                },
                icon: const Icon(Icons.add),
                label: Text(earned ? 'Add another' : "I've done this"),
              ),
            ),
          for (final a in entry.awards)
            _AwardCard(
              award: a,
              isMine: isMine,
              onWithdraw: onWithdraw == null || a.source != 'member'
                  ? null
                  : () async {
                      final navigator = Navigator.of(context);
                      await onWithdraw!(a);
                      if (navigator.mounted) navigator.pop();
                    },
            ),
        ],
      ),
    );
  }
}

class _AwardCard extends ConsumerWidget {
  const _AwardCard({
    required this.award,
    required this.isMine,
    this.onWithdraw,
  });

  final MyAchievement award;
  final bool isMine;
  final Future<void> Function()? onWithdraw;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final muted = theme.textTheme.bodyMedium?.copyWith(
      color: theme.colorScheme.onSurfaceVariant,
    );
    final eventDate = award.eventDate == null
        ? null
        : DateFormat('d MMM yyyy').format(parseLocalDate(award.eventDate!));
    final url = award.resultsUrl == null
        ? null
        : Uri.tryParse(award.resultsUrl!);
    return Card(
      margin: const EdgeInsets.only(top: 8),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 8, 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (award.eventName != null)
              Text(award.eventName!, style: theme.textTheme.titleMedium),
            if (eventDate != null || award.finishTimeS != null)
              Text(
                [
                  ?eventDate,
                  if (award.finishTimeS != null)
                    formatFinishTime(award.finishTimeS!),
                ].join(' · '),
                style: theme.textTheme.bodyLarge,
              ),
            Text(
              award.period != null
                  ? 'Earned for ${award.period} · ${earnedOn(award.earnedAt)}'
                  : 'Earned ${earnedOn(award.earnedAt)}'
                        '${award.source == 'member' ? ' · added by ${isMine ? 'you' : 'them'}' : ''}',
              style: muted,
            ),
            if (isMine && award.notes != null) ...[
              const SizedBox(height: 4),
              Text(award.notes!, style: theme.textTheme.bodyMedium),
            ],
            Wrap(
              children: [
                if (url != null && url.hasScheme)
                  TextButton.icon(
                    onPressed: () => openLink(context, ref, url),
                    icon: const Icon(Icons.open_in_new),
                    label: const Text('Results'),
                  ),
                if (onWithdraw != null)
                  TextButton.icon(
                    key: const ValueKey('badgeWithdraw'),
                    onPressed: () async {
                      final ok = await showDialog<bool>(
                        context: context,
                        builder: (context) => AlertDialog(
                          title: const Text('Remove this badge?'),
                          content: const Text(
                            'You can add it again later if you change your mind.',
                          ),
                          actions: [
                            TextButton(
                              onPressed: () => Navigator.pop(context, false),
                              child: const Text('Keep'),
                            ),
                            TextButton(
                              onPressed: () => Navigator.pop(context, true),
                              child: const Text('Remove'),
                            ),
                          ],
                        ),
                      );
                      if (ok == true) await onWithdraw!();
                    },
                    icon: const Icon(Icons.delete_outline),
                    label: const Text('Remove'),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
