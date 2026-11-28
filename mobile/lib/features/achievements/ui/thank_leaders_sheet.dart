import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import '../data/achievements_repository.dart';
import '../logic/check_in_rules.dart';
import 'check_in_card.dart' show checkInErrorMessage;

/// "Thanks for leading today!" after a yes (D146). Optional and one tap: the
/// leaders are ticked already, the note is optional and only they see it.
Future<void> showThankLeadersSheet(
  BuildContext context, {
  required int clubId,
  required String sessionId,
  required List<ThankTarget> targets,
}) => showModalBottomSheet<void>(
  context: context,
  isScrollControlled: true,
  showDragHandle: true,
  useSafeArea: true,
  builder: (_) =>
      ThankLeadersSheet(clubId: clubId, sessionId: sessionId, targets: targets),
);

class ThankLeadersSheet extends ConsumerStatefulWidget {
  const ThankLeadersSheet({
    super.key,
    required this.clubId,
    required this.sessionId,
    required this.targets,
  });

  final int clubId;
  final String sessionId;
  final List<ThankTarget> targets;

  @override
  ConsumerState<ThankLeadersSheet> createState() => _ThankLeadersSheetState();
}

class _ThankLeadersSheetState extends ConsumerState<ThankLeadersSheet> {
  late final Set<String> _selected = {
    for (final t in widget.targets) t.memberId,
  };
  final _note = TextEditingController();
  bool _sending = false;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    final messenger = ScaffoldMessenger.of(context);
    final navigator = Navigator.of(context);
    final repo = ref.read(achievementsRepositoryProvider);
    setState(() => _sending = true);
    var sent = 0;
    ApiException? failure;
    for (final t in widget.targets) {
      if (!_selected.contains(t.memberId)) continue;
      try {
        await repo.thank(
          widget.clubId,
          widget.sessionId,
          t.memberId,
          message: _note.text,
        );
        sent++;
      } on ApiException catch (e) {
        failure = e;
      }
    }
    if (!mounted) return;
    setState(() => _sending = false);
    if (failure != null && sent == 0) {
      messenger.showSnackBar(
        SnackBar(content: Text(checkInErrorMessage(failure))),
      );
      return;
    }
    navigator.pop();
    messenger.showSnackBar(
      SnackBar(
        content: Text(
          failure == null
              ? 'Thanks sent. That will make their day!'
              : "Some thanks couldn't be sent. Try again from the run page.",
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final single = widget.targets.length == 1;
    return Padding(
      padding: EdgeInsets.fromLTRB(
        20,
        0,
        20,
        16 + MediaQuery.viewInsetsOf(context).bottom,
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            single
                ? 'Thank ${widget.targets.single.name}?'
                : 'Thank your leaders?',
            style: theme.textTheme.titleLarge,
          ),
          const SizedBox(height: 4),
          Text(
            'Leaders give up their own run so everyone gets home together. '
            'A quick thank-you means a lot. Only they see your note.',
            style: theme.textTheme.bodyMedium?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: 8),
          if (!single)
            for (final t in widget.targets)
              CheckboxListTile(
                contentPadding: EdgeInsets.zero,
                value: _selected.contains(t.memberId),
                onChanged: _sending
                    ? null
                    : (v) => setState(
                        () => v == true
                            ? _selected.add(t.memberId)
                            : _selected.remove(t.memberId),
                      ),
                title: Text(t.name),
                subtitle: Text(t.role),
              ),
          const SizedBox(height: 8),
          TextField(
            key: const ValueKey('thanksNote'),
            controller: _note,
            enabled: !_sending,
            maxLength: 500,
            minLines: 1,
            maxLines: 4,
            textCapitalization: TextCapitalization.sentences,
            decoration: const InputDecoration(
              labelText: 'Add a note (optional)',
              hintText: 'Thanks for leading today!',
            ),
          ),
          const SizedBox(height: 8),
          FilledButton.icon(
            key: const ValueKey('thanksSend'),
            style: FilledButton.styleFrom(minimumSize: const Size(0, 48)),
            onPressed: _sending || _selected.isEmpty ? null : _send,
            icon: _sending
                ? const SizedBox(
                    width: 18,
                    height: 18,
                    child: CircularProgressIndicator(strokeWidth: 2),
                  )
                : const Icon(Icons.favorite),
            label: const Text('Send thanks'),
          ),
          TextButton(
            style: TextButton.styleFrom(minimumSize: const Size(0, 48)),
            onPressed: _sending ? null : () => Navigator.of(context).pop(),
            child: const Text('Not now'),
          ),
        ],
      ),
    );
  }
}
