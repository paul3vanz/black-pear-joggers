import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/auth/accounts_controller.dart';
import '../../../core/auth/session_expiry.dart';
import '../../../core/db/app_database.dart';
import '../../../core/util/clock.dart';
import '../../groups/data/group_dtos.dart';
import '../../groups/data/summary_dtos.dart';
import '../../groups/ui/group_access.dart';
import '../../groups/ui/groups_providers.dart';
import '../../membership/ui/membership_providers.dart';
import '../../runs/ui/run_format.dart';
import '../data/achievements_repository.dart';
import '../logic/check_in_rules.dart';
import 'achievements_providers.dart';
import 'thank_leaders_sheet.dart';

/// Friendly text for a refused check-in or thanks.
String checkInErrorMessage(ApiException e) {
  if (e.isNetworkError) return 'You need a connection to do that.';
  return switch (e.code) {
    'check_in_closed' =>
      'That run was more than a week ago, so it can no longer be changed.',
    'not_started' => 'You can answer once the run has started.',
    'session_cancelled' => 'That run was cancelled.',
    'not_checked_in' => 'Say you made it first.',
    _ => e.message,
  };
}

/// Saves a "Did you make it?" answer and, after a yes, offers to thank the
/// leaders. Celebrations for any badge it earned wait until the sheet closes.
Future<void> answerCheckIn(
  BuildContext context,
  WidgetRef ref, {
  required Session session,
  required bool attended,
}) async {
  final messenger = ScaffoldMessenger.of(context);
  final repo = ref.read(achievementsRepositoryProvider);
  final pause = ref.read(celebrationPauseProvider.notifier);
  final sub = ref.read(activeSubProvider);
  final handleExpiry = ref.read(sessionExpiryHandlerProvider);
  final groups = decodeGroups(session.groupsJson);
  final summary = decodeSummary(session.summaryJson);
  final myId = ref.read(myMemberIdProvider);
  final myGroup =
      ref.read(myAttendanceProvider(session.id)).value?.groupId ??
      summary?.myGroupId;

  pause.hold();
  try {
    final result = await repo.checkIn(
      session.clubId,
      session.id,
      attended: attended,
    );
    switch (result.outcome) {
      case WriteOutcome.rejected:
        messenger.showSnackBar(
          SnackBar(content: Text(checkInErrorMessage(result.error!))),
        );
      case WriteOutcome.queued:
        messenger.showSnackBar(
          const SnackBar(content: Text("Saved, will sync when you're online")),
        );
      case WriteOutcome.saved:
        if (!attended) break;
        final targets = leadersToThank(
          session,
          groups,
          myGroupId: myGroup,
          myMemberId: myId,
        );
        if (targets.isNotEmpty && context.mounted) {
          await showThankLeadersSheet(
            context,
            clubId: session.clubId,
            sessionId: session.id,
            targets: targets,
          );
        }
    }
  } on Object catch (e) {
    if (sub == null || !await handleExpiry(sub, e)) {
      messenger.showSnackBar(
        SnackBar(content: Text(checkInErrorMessage(ApiException.from(e)))),
      );
    }
  } finally {
    pause.release();
  }
}

/// "Did you make it?" on a run page: shown from the start of the run until a
/// week later, whether or not the member signed up (D143). Once answered it
/// says so, with Change and (after a yes) a way to thank the leaders.
class CheckInCard extends ConsumerStatefulWidget {
  const CheckInCard({super.key, required this.session});

  final Session session;

  @override
  ConsumerState<CheckInCard> createState() => _CheckInCardState();
}

class _CheckInCardState extends ConsumerState<CheckInCard> {
  bool _changing = false;
  bool _busy = false;

  Future<void> _answer(bool attended) async {
    setState(() => _busy = true);
    await answerCheckIn(
      context,
      ref,
      session: widget.session,
      attended: attended,
    );
    if (mounted) {
      setState(() {
        _busy = false;
        _changing = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = widget.session;
    final now = ref.watch(nowProvider);
    if (!canCheckIn(session, now)) return const SizedBox.shrink();
    final row = ref.watch(checkInProvider(session.id)).value;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;

    if (row == null || _changing) {
      return _QuestionCard(
        key: const ValueKey('checkInQuestion'),
        title: 'Did you make it?',
        subtitle: row == null
            ? (session.countsForAchievements
                  ? 'Let us know if you came along. It counts towards your '
                        'club run badges.'
                  : 'Let us know if you came along.')
            : 'Change your answer.',
        busy: _busy,
        onYes: () => unawaited(_answer(true)),
        onNo: () => unawaited(_answer(false)),
        onCancel: row == null ? null : () => setState(() => _changing = false),
      );
    }

    final myId = ref.watch(myMemberIdProvider);
    final summary = decodeSummary(session.summaryJson);
    final myGroup =
        ref.watch(myAttendanceProvider(session.id)).value?.groupId ??
        row.groupId ??
        summary?.myGroupId;
    final targets = row.attended
        ? leadersToThank(
            session,
            decodeGroups(session.groupsJson),
            myGroupId: myGroup,
            myMemberId: myId,
          )
        : const <ThankTarget>[];
    final thanked = row.thankedLeaderIds
        .split(',')
        .where((s) => s.isNotEmpty)
        .toSet();
    final allThanked =
        targets.isNotEmpty &&
        targets.every((t) => thanked.contains(t.memberId));

    return Card(
      key: const ValueKey('checkInAnswered'),
      margin: const EdgeInsets.symmetric(vertical: 6),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 8, 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(
                  row.attended ? Icons.check_circle : Icons.cancel_outlined,
                  color: row.attended
                      ? scheme.primary
                      : scheme.onSurfaceVariant,
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Text(
                    row.attended
                        ? (row.led
                              ? 'You led this run. Thank you!'
                              : 'You made it. Nice one!')
                        : "You didn't make it this time.",
                    style: theme.textTheme.titleSmall,
                  ),
                ),
                if (row.pending)
                  Padding(
                    padding: const EdgeInsets.only(left: 8),
                    child: Text(
                      'Sending…',
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
                  ),
              ],
            ),
            Wrap(
              alignment: WrapAlignment.end,
              spacing: 4,
              children: [
                if (targets.isNotEmpty && !row.pending)
                  allThanked
                      ? TextButton.icon(
                          onPressed: null,
                          icon: const Icon(Icons.favorite),
                          label: const Text('Thanked'),
                        )
                      : TextButton.icon(
                          key: const ValueKey('checkInThank'),
                          style: TextButton.styleFrom(
                            minimumSize: const Size(0, 44),
                          ),
                          onPressed: () => unawaited(
                            showThankLeadersSheet(
                              context,
                              clubId: session.clubId,
                              sessionId: session.id,
                              targets: [
                                for (final t in targets)
                                  if (!thanked.contains(t.memberId)) t,
                              ],
                            ),
                          ),
                          icon: const Icon(Icons.favorite_border),
                          label: Text(
                            targets.length == 1
                                ? 'Thank ${_first(targets.single.name)}'
                                : 'Thank your leaders',
                          ),
                        ),
                TextButton(
                  key: const ValueKey('checkInChange'),
                  style: TextButton.styleFrom(minimumSize: const Size(0, 44)),
                  onPressed: () => setState(() => _changing = true),
                  child: const Text('Change'),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

String _first(String name) => name.split(' ').first;

/// The question with its two one-tap answers.
class _QuestionCard extends StatelessWidget {
  const _QuestionCard({
    super.key,
    required this.title,
    required this.subtitle,
    required this.busy,
    required this.onYes,
    required this.onNo,
    this.onCancel,
  });

  final String title;
  final String subtitle;
  final bool busy;
  final VoidCallback onYes;
  final VoidCallback onNo;
  final VoidCallback? onCancel;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Card(
      margin: const EdgeInsets.symmetric(vertical: 6),
      color: scheme.secondaryContainer,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Icon(Icons.directions_run, color: scheme.onSecondaryContainer),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        title,
                        style: theme.textTheme.titleSmall?.copyWith(
                          color: scheme.onSecondaryContainer,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        subtitle,
                        style: theme.textTheme.bodyMedium?.copyWith(
                          color: scheme.onSecondaryContainer,
                        ),
                      ),
                    ],
                  ),
                ),
                if (onCancel != null)
                  IconButton(
                    tooltip: 'Keep my answer',
                    onPressed: onCancel,
                    icon: const Icon(Icons.close),
                  ),
              ],
            ),
            const SizedBox(height: 12),
            CheckInButtons(busy: busy, onYes: onYes, onNo: onNo),
          ],
        ),
      ),
    );
  }
}

/// "Yes, I made it!" / "No, I didn't" side by side, stacked on narrow
/// screens or large text.
class CheckInButtons extends StatelessWidget {
  const CheckInButtons({
    super.key,
    required this.busy,
    required this.onYes,
    required this.onNo,
  });

  final bool busy;
  final VoidCallback onYes;
  final VoidCallback onNo;

  @override
  Widget build(BuildContext context) {
    final yes = FilledButton.icon(
      key: const ValueKey('checkInYes'),
      style: FilledButton.styleFrom(minimumSize: const Size(0, 48)),
      onPressed: busy ? null : onYes,
      icon: busy
          ? const SizedBox(
              width: 18,
              height: 18,
              child: CircularProgressIndicator(strokeWidth: 2),
            )
          : const Icon(Icons.check),
      label: const Text('Yes, I made it!'),
    );
    final no = OutlinedButton(
      key: const ValueKey('checkInNo'),
      style: OutlinedButton.styleFrom(minimumSize: const Size(0, 48)),
      onPressed: busy ? null : onNo,
      child: const Text("No, I didn't"),
    );
    return LayoutBuilder(
      builder: (context, constraints) {
        final wide =
            constraints.maxWidth >= 320 &&
            MediaQuery.textScalerOf(context).scale(14) <= 18;
        return wide
            ? Row(
                children: [
                  Expanded(flex: 3, child: yes),
                  const SizedBox(width: 8),
                  Expanded(flex: 2, child: no),
                ],
              )
            : Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [yes, const SizedBox(height: 8), no],
              );
      },
    );
  }
}

/// The Runs tab prompt: runs you said you'd come to that have finished in the
/// last week and that you haven't answered yet (at most two, newest first).
class CheckInPrompts extends ConsumerWidget {
  const CheckInPrompts({super.key});

  static const maxShown = 2;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final clubId = ref.watch(activeClubIdProvider);
    final now = ref.watch(nowProvider);
    final since = localDateString(now.subtract(checkInWindow));
    final sessions = ref.watch(recentSessionsProvider((clubId, since))).value;
    final checkIns = ref.watch(checkInsProvider(clubId)).value;
    if (sessions == null || checkIns == null) return const SizedBox.shrink();
    final answered = {for (final c in checkIns) c.sessionId: c};
    final due = [
      for (final s in sessions)
        if (checkInPromptDue(
          s,
          decodeSummary(s.summaryJson),
          answered[s.id],
          now,
        ))
          s,
    ];
    if (due.isEmpty) return const SizedBox.shrink();
    return Column(
      key: const ValueKey('checkInPrompts'),
      children: [for (final s in due.take(maxShown)) _PromptCard(session: s)],
    );
  }
}

final recentSessionsProvider =
    StreamProvider.family<List<Session>, (int, String)>(
      (ref, key) => ref
          .watch(achievementsRepositoryProvider)
          .watchRecentSessions(key.$1, key.$2),
    );

class _PromptCard extends ConsumerStatefulWidget {
  const _PromptCard({required this.session});

  final Session session;

  @override
  ConsumerState<_PromptCard> createState() => _PromptCardState();
}

class _PromptCardState extends ConsumerState<_PromptCard> {
  bool _busy = false;

  Future<void> _answer(bool attended) async {
    setState(() => _busy = true);
    await answerCheckIn(
      context,
      ref,
      session: widget.session,
      attended: attended,
    );
    if (mounted) setState(() => _busy = false);
  }

  @override
  Widget build(BuildContext context) {
    final s = widget.session;
    final now = ref.watch(nowProvider);
    final yesterday = localDateString(now.subtract(const Duration(days: 1)));
    final day = s.localDate == localDateString(now)
        ? 'Today'
        : s.localDate == yesterday
        ? 'Yesterday'
        : longDate(s.localDate);
    return _QuestionCard(
      key: ValueKey('checkInPrompt-${s.id}'),
      title: 'Did you make it to ${s.title}?',
      subtitle: '$day, ${timeRange(s.localStartTime, s.localEndTime)}',
      busy: _busy,
      onYes: () => unawaited(_answer(true)),
      onNo: () => unawaited(_answer(false)),
    );
  }
}
