import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import '../../runs/ui/session_actions.dart';
import '../data/group_dtos.dart';
import '../data/groups_repository.dart';
import 'group_access.dart';
import 'group_format.dart';
import 'member_picker.dart';

/// "Leaders" on the edit-group screen, for the committee and admin: who leads
/// the group, a way to take someone off, and **Set leader** to name a member
/// (for example a leader who is not on the app yet). Online-only, like other
/// group writes; the server enforces the rights and the one-group-per-leader
/// rule (D108).
class GroupLeadersCard extends ConsumerWidget {
  const GroupLeadersCard({
    super.key,
    required this.sessionId,
    required this.group,
  });

  final String sessionId;
  final Group group;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('Leaders', style: theme.textTheme.titleSmall),
            if (group.leaders.isEmpty)
              const Padding(
                padding: EdgeInsets.only(top: 8),
                child: Text('No leader yet.'),
              ),
            for (final l in group.leaders)
              ListTile(
                key: ValueKey('leader-${l.memberId}'),
                contentPadding: EdgeInsets.zero,
                title: Text(l.displayName),
                subtitle: Text(_roleLabel(l.role)),
                trailing: IconButton(
                  tooltip: 'Remove ${l.displayName}',
                  icon: const Icon(Icons.person_remove_outlined),
                  onPressed: () => unawaited(_remove(context, ref, l)),
                ),
              ),
            const SizedBox(height: 8),
            OutlinedButton.icon(
              key: const ValueKey('set-leader'),
              onPressed: () => unawaited(_set(context, ref)),
              icon: const Icon(Icons.person_add_alt_1_outlined),
              label: const Text('Set leader'),
            ),
          ],
        ),
      ),
    );
  }

  static String _roleLabel(String role) => leaderRoles
      .firstWhere((r) => r.$1 == role, orElse: () => (role, role))
      .$2;

  /// The server's own wording for a refusal about someone else ("Sam is already
  /// leading a group on this run"); the shared text says "You".
  static String _message(Object error) {
    final api = ApiException.from(error);
    if (api.code == 'already_leading' && api.body['message'] is String) {
      return api.body['message']! as String;
    }
    return groupErrorMessage(error);
  }

  Future<void> _set(BuildContext context, WidgetRef ref) async {
    final pick = await showMemberPicker(
      context,
      title: 'Set leader',
      // Includes members who have never linked, so a leader who is not
      // registered yet can still be put on the group.
      includeUnregistered: true,
    );
    final member = pick?.member;
    final unregistered = pick?.unregistered;
    final name = member?.displayName ?? unregistered?.displayName;
    if (name == null || !context.mounted) return;
    var role = 'leader';
    if (hasLeaderRole(group)) {
      // The group has its leader: the only way to add a person is as a helper.
      final chosen = await showDialog<String>(
        context: context,
        builder: (dialog) => SimpleDialog(
          title: Text('How will $name help lead?'),
          children: [
            for (final (value, label) in roleOptionsFor(group))
              SimpleDialogOption(
                onPressed: () => Navigator.of(dialog).pop(value),
                child: Text(label),
              ),
          ],
        ),
      );
      if (chosen == null || !context.mounted) return;
      role = chosen;
    }
    final repo = ref.read(groupsRepositoryProvider);
    await runWrite(
      context,
      ref,
      () => member != null
          ? repo.setLeader(sessionId, group.id, member.memberId, role: role)
          : repo.setLeaderByAthlete(
              sessionId,
              group.id,
              unregistered!.athleteId,
              role: role,
            ),
      success: '$name is set as ${_roleLabel(role).toLowerCase()}',
      errorMessage: _message,
    );
  }

  Future<void> _remove(
    BuildContext context,
    WidgetRef ref,
    GroupLeader leader,
  ) async {
    final yes = await confirm(
      context,
      title: 'Remove ${leader.displayName}?',
      message:
          'They stop leading this group and are taken out of it. If nobody '
          'else leads it, the group asks for a leader again.',
      action: 'Remove',
    );
    if (!yes || !context.mounted) return;
    await runWrite(
      context,
      ref,
      () => ref
          .read(groupsRepositoryProvider)
          .removeLeader(sessionId, group.id, leader.memberId),
      success: '${leader.displayName} removed',
      errorMessage: _message,
    );
  }
}
