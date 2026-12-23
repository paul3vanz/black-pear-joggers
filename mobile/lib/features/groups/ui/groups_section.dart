import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/util/open_link.dart';
import '../../../core/util/clock.dart';
import '../../../core/db/app_database.dart';
import '../../messages/ui/messages_providers.dart';
import '../../runs/logic/run_modes.dart';
import '../../runs/ui/runs_providers.dart';
import '../../runs/ui/session_actions.dart';
import '../data/group_dtos.dart';
import '../data/groups_repository.dart';
import 'attendance_actions.dart';
import 'group_access.dart';
import 'group_actions.dart';
import 'group_card.dart';
import 'group_format.dart';
import 'routes_card.dart';
import 'groups_providers.dart';
import 'respond_card.dart';

/// The "Groups" section of the session detail screen: a card per group
/// (fastest first), the caller's choices and the buttons to offer to lead one.
/// For a cancelled or finished run it is read-only.
class GroupsSection extends ConsumerWidget {
  const GroupsSection({super.key, required this.session});

  final Session session;

  String get _base => '/runs/${session.id}/groups';

  Future<void> _write(
    BuildContext context,
    WidgetRef ref,
    Future<Object?> Function(GroupsRepository repo) action, {
    String? success,
  }) => runWrite(
    context,
    ref,
    () => action(ref.read(groupsRepositoryProvider)),
    success: success,
    errorMessage: groupErrorMessage,
  );

  Future<void> _delete(BuildContext context, WidgetRef ref, Group g) async {
    final ok = await confirm(
      context,
      title: 'Delete this group?',
      message: "People who chose it will be moved to 'no group yet'.",
      action: 'Delete',
    );
    if (!ok || !context.mounted) return;
    await _write(
      context,
      ref,
      (repo) => repo.deleteGroup(session.id, g.id),
      success: 'Group deleted',
    );
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final groups = ref.watch(sessionGroupsProvider(session.id)).value ?? [];
    final units = ref.watch(unitPrefsProvider);
    final resp = myResponse(ref, session.id);
    final myId = ref.watch(myMemberIdProvider);
    final isCommittee = ref.watch(canManageRunsProvider);
    final open = isRunOpen(session, ref.watch(nowProvider));
    final routes = session.groupMode == 'routes';
    // One group per leader per run (D108): once you lead one, no more offers.
    final ledByMe = groupLedBy(groups, myId);
    // A coached session whose coordinator is the coach isn't asking anybody
    // else to lead (D162); the coach themself can still take the group.
    final coachName = coachNameOf(
      mode: session.groupMode,
      coordinatorMemberId: session.coordinatorMemberId,
      coordinatorName: session.coordinatorName,
    );
    final coachedByOther =
        coachName != null && session.coordinatorMemberId != myId;
    final buttons = _Buttons(
      base: _base,
      showAddRoute: open && ref.watch(canAddRoutesProvider(session)),
      showLead:
          open &&
          ledByMe == null &&
          !coachedByOther &&
          !(session.groupMode == 'single' && groups.isNotEmpty),
    );
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const SizedBox(height: 8),
        Text(
          groupsHeading(session.groupMode),
          style: theme.textTheme.titleLarge?.copyWith(
            fontWeight: FontWeight.w700,
          ),
        ),
        const SizedBox(height: 4),
        Text(groupsIntro(session.groupMode), style: theme.textTheme.bodyMedium),
        if (open && showsPaceGroupsNote(session.groupMode)) ...[
          const SizedBox(height: 4),
          Text(
            paceGroupsNote,
            style: theme.textTheme.bodySmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
        ],
        // A leader of this run can talk to the committee and the other leaders (D125).
        if (ledByMe != null && !isEventLikeMode(session.groupMode))
          Align(
            alignment: Alignment.centerLeft,
            child: TextButton.icon(
              key: const ValueKey('leaders-thread-link'),
              onPressed: () =>
                  unawaited(context.push('/runs/${session.id}/leaders-chat')),
              icon: const Icon(Icons.groups_outlined),
              label: const Text('Leaders thread'),
            ),
          ),
        if (routes && open) MyPaceTile(session: session),
        const SizedBox(height: 8),
        if (session.usesRoutes || routes)
          RoutesCard(
            session: session,
            canManage:
                isCommittee ||
                (myId != null && session.coordinatorMemberId == myId),
            open: open,
          ),
        // A coached session with its coach set just shows who coaches it: no
        // "nobody has offered" card, nothing to pick (D162).
        if (groups.isEmpty && coachName != null) ...[
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 8),
            child: Row(
              children: [
                const Icon(Icons.sports_outlined),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    'Coached by $coachName',
                    style: theme.textTheme.titleMedium,
                  ),
                ),
              ],
            ),
          ),
          buttons,
        ] else if (groups.isEmpty)
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [Text(noGroupsYetText(session.groupMode)), buttons],
              ),
            ),
          )
        else ...[
          for (final g in groups)
            _card(
              context,
              ref,
              g,
              units,
              resp,
              myId,
              isCommittee,
              open,
              ledByMe,
            ),
          buttons,
        ],
      ],
    );
  }

  Widget _card(
    BuildContext context,
    WidgetRef ref,
    Group g,
    UnitPrefs units,
    MyResponse resp,
    String? myId,
    bool isCommittee,
    bool open,
    Group? ledByMe,
  ) {
    final mine = resp.groupId == g.id && resp.status != 'not_going';
    final leading = myId != null && g.isLedBy(myId);
    final canEdit =
        open &&
        canEditGroup(
          group: g,
          session: session,
          myMemberId: myId,
          isCommittee: isCommittee,
        );
    return GroupCard(
      key: ValueKey(g.id),
      group: g,
      units: units,
      isMine: mine,
      isLeading: leading,
      onOpenRoute: routeUri(g.routeUrl) == null
          ? null
          : () => unawaited(openLink(context, ref, routeUri(g.routeUrl)!)),
      joinLabel: session.groupMode == 'routes' || g.kind == 'route'
          ? "I'm doing this route"
          : 'Join this group',
      // Leaders are already in the group they lead (the server marks them
      // going), so they get no Join / Leave.
      // Someone leading another group of this run is held back until they step
      // down from it (D108).
      onJoin: open && !mine && !leading
          ? () => ledByMe != null
                ? unawaited(
                    showLeadingElsewhere(context, ref, session, ledByMe, units),
                  )
                : unawaited(
                    respondToRun(
                      context,
                      ref,
                      session: session,
                      status: 'going',
                      groupId: g.id,
                    ),
                  )
          : null,
      onLeave: open && mine && !leading
          ? () => unawaited(
              respondToRun(context, ref, session: session, status: 'going'),
            )
          : null,
      // Not offered on other groups of a run you already lead in (D108).
      onLeadToo: open && !leading && ledByMe == null
          ? () => unawaited(joinAsLeaderWithRole(context, ref, session, g))
          : null,
      onStepDown: open && leading
          ? () => unawaited(stepDownFrom(context, ref, session, g))
          : null,
      onEdit: canEdit
          ? () => unawaited(context.push('$_base/${g.id}/edit'))
          : null,
      onDelete: canEdit ? () => unawaited(_delete(context, ref, g)) : null,
      onChat:
          canChatIn(
            group: g,
            session: session,
            myMemberId: myId,
            inGroup: mine,
            isCommittee: isCommittee,
          )
          ? () => unawaited(context.push('$_base/${g.id}/chat'))
          : null,
      chatUnread:
          (ref.watch(threadStateProvider(g.id)).value?.unreadCount ?? 0) > 0,
      // Who is going, with photos, names and paces, sits in the card itself.
      attendees: ref
          .watch(sessionPlanProvider(session.id))
          .value
          ?.forGroup(g.id)
          ?.attendees,
    );
  }
}

class _Buttons extends StatelessWidget {
  const _Buttons({
    required this.base,
    required this.showAddRoute,
    required this.showLead,
  });

  final String base;
  final bool showAddRoute;
  final bool showLead;

  @override
  Widget build(BuildContext context) {
    if (!showAddRoute && !showLead) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: Wrap(
        spacing: 8,
        children: [
          if (showAddRoute)
            FilledButton.icon(
              onPressed: () => unawaited(
                context.push('$base/new?kind=route&intent=add&lead=false'),
              ),
              icon: const Icon(Icons.add_road),
              label: const Text('Add route'),
            ),
          if (showLead)
            OutlinedButton.icon(
              onPressed: () => unawaited(context.push('$base/new?intent=lead')),
              icon: const Icon(Icons.flag_outlined),
              label: const Text('Lead a group'),
            ),
        ],
      ),
    );
  }
}
