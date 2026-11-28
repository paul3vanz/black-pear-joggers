import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../core/auth/accounts_controller.dart';
import '../../../core/auth/session_expiry.dart';
import '../../../core/db/app_database.dart';
import '../../../core/util/clock.dart';
import '../../membership/ui/membership_providers.dart';
import '../../runs/ui/run_format.dart' show parseLocalDate;
import '../data/achievement_dtos.dart';
import '../data/achievements_repository.dart';
import '../logic/check_in_rules.dart';
import 'achievement_badge.dart';
import 'achievements_providers.dart';

/// `/profile/achievements/add`: claim an achievement yourself (D145). Only the
/// type is required (plus the event name where a badge needs it, e.g. a new
/// parkrun). It is awarded at once, with no approval, and may be from before
/// the app. "This also counts as" claims several badges with one entry.
class SubmitAchievementScreen extends ConsumerStatefulWidget {
  const SubmitAchievementScreen({super.key, this.initialCode});

  /// Pre-selects this achievement (from a badge's detail sheet).
  final String? initialCode;

  @override
  ConsumerState<SubmitAchievementScreen> createState() =>
      _SubmitAchievementScreenState();
}

class _SubmitAchievementScreenState
    extends ConsumerState<SubmitAchievementScreen> {
  String? _primary;
  final _also = <String>{};
  final _event = TextEditingController();
  final _time = TextEditingController();
  final _url = TextEditingController();
  final _notes = TextEditingController();
  String? _date;
  bool _saving = false;
  String? _error;
  final _formKey = GlobalKey<FormState>();

  @override
  void dispose() {
    _event.dispose();
    _time.dispose();
    _url.dispose();
    _notes.dispose();
    super.dispose();
  }

  Future<void> _pickDate() async {
    final now = ref.read(clockProvider)();
    final picked = await showDatePicker(
      context: context,
      initialDate: _date == null ? now : parseLocalDate(_date!),
      firstDate: DateTime(1950),
      lastDate: now,
      helpText: 'When was it?',
    );
    if (picked != null) setState(() => _date = localDateString(picked));
  }

  Future<void> _submit(List<AchievementDef> defs) async {
    final primary = _primary;
    if (primary == null || !_formKey.currentState!.validate()) return;
    final messenger = ScaffoldMessenger.of(context);
    final navigator = Navigator.of(context);
    final sub = ref.read(activeSubProvider);
    final handleExpiry = ref.read(sessionExpiryHandlerProvider);
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final result = await ref
          .read(achievementsRepositoryProvider)
          .claim(
            ref.read(activeClubIdProvider),
            achievementIds: [primary, ..._also],
            eventName: _event.text,
            eventDate: _date,
            finishTimeS: parseFinishTime(_time.text),
            resultsUrl: _url.text,
            notes: _notes.text,
          );
      if (!mounted) return;
      switch (result.outcome) {
        case WriteOutcome.rejected:
          setState(() {
            _saving = false;
            _error = result.error!.message;
          });
          return;
        case WriteOutcome.queued:
          messenger.showSnackBar(
            const SnackBar(
              content: Text("Saved. It will be added when you're back online."),
            ),
          );
        case WriteOutcome.saved:
          if (result.awarded.isEmpty) {
            messenger.showSnackBar(
              const SnackBar(
                content: Text('You already have that badge. Nice!'),
              ),
            );
          }
        // Otherwise the celebration pop-up says it.
      }
      navigator.pop();
    } on Object catch (e) {
      if (sub != null && await handleExpiry(sub, e)) return;
      if (mounted) {
        setState(() {
          _saving = false;
          _error = '$e';
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final clubId = ref.watch(activeClubIdProvider);
    final defs =
        ref.watch(achievementDefsProvider(clubId)).value ??
        const <AchievementDef>[];
    final mine = ref.watch(myAchievementsProvider(clubId)).value ?? const [];
    final year = ref.watch(nowProvider).year;
    final held = earnedIds(mine, year: year);
    final claimable = [
      for (final d in defs)
        if (d.claimable && d.active) d,
    ];
    if (_primary == null && widget.initialCode != null) {
      final match = claimable.where((d) => d.code == widget.initialCode);
      if (match.isNotEmpty) _primary = match.first.id;
    }
    final byId = {for (final d in claimable) d.id: d};
    final primary = byId[_primary];
    final needsEvent = [
      primary,
      for (final id in _also) byId[id],
    ].any((d) => d != null && d.requires.split(',').contains('eventName'));
    // One-off badges not yet held, offered as "this also counts as".
    final extras = [
      for (final d in claimable)
        if (d.id != _primary && d.repeat == 'once' && !held.contains(d.id)) d,
    ];
    final theme = Theme.of(context);

    return Scaffold(
      appBar: AppBar(title: const Text('Add an achievement')),
      body: SafeArea(
        child: claimable.isEmpty
            ? const Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: Text(
                    'Achievements are still loading. Check your connection '
                    'and try again.',
                    textAlign: TextAlign.center,
                  ),
                ),
              )
            : Form(
                key: _formKey,
                child: ListView(
                  padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
                  children: [
                    Text(
                      'Celebrate a milestone, recent or from years ago. It '
                      'goes straight onto your profile.',
                      style: theme.textTheme.bodyMedium,
                    ),
                    const SizedBox(height: 16),
                    Text(
                      'What did you achieve?',
                      style: theme.textTheme.titleSmall,
                    ),
                    const SizedBox(height: 8),
                    for (final category in achievementCategories)
                      if (claimable.any((d) => d.category == category)) ...[
                        Padding(
                          padding: const EdgeInsets.only(top: 8, bottom: 4),
                          child: Text(
                            categoryLabel(category),
                            style: theme.textTheme.labelLarge?.copyWith(
                              color: theme.colorScheme.onSurfaceVariant,
                            ),
                          ),
                        ),
                        Wrap(
                          spacing: 8,
                          runSpacing: 4,
                          children: [
                            for (final d in claimable)
                              if (d.category == category)
                                ChoiceChip(
                                  key: ValueKey('claim-${d.code}'),
                                  avatar: AchievementBadge(
                                    category: d.category,
                                    badge: d.badge,
                                    size: 24,
                                  ),
                                  label: Text(
                                    d.repeat == 'once' && held.contains(d.id)
                                        ? '${d.name} ✓'
                                        : d.name,
                                  ),
                                  selected: _primary == d.id,
                                  onSelected: _saving
                                      ? null
                                      : (_) => setState(() {
                                          _primary = d.id;
                                          _also.remove(d.id);
                                          _error = null;
                                        }),
                                ),
                          ],
                        ),
                      ],
                    if (primary != null) ...[
                      const SizedBox(height: 16),
                      Text(
                        primary.description,
                        style: theme.textTheme.bodyMedium?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                      if (primary.repeat == 'once' && held.contains(primary.id))
                        Padding(
                          padding: const EdgeInsets.only(top: 4),
                          child: Text(
                            'You already have this one.',
                            style: theme.textTheme.bodyMedium,
                          ),
                        ),
                      const SizedBox(height: 16),
                      TextFormField(
                        key: const ValueKey('claimEvent'),
                        controller: _event,
                        enabled: !_saving,
                        maxLength: 150,
                        textCapitalization: TextCapitalization.words,
                        decoration: InputDecoration(
                          labelText: needsEvent
                              ? 'Event name'
                              : 'Event name (optional)',
                          hintText: 'e.g. Worcester parkrun',
                        ),
                        validator: (v) =>
                            needsEvent && (v == null || v.trim().isEmpty)
                            ? 'Add the event name for this badge'
                            : null,
                      ),
                      const SizedBox(height: 8),
                      InkWell(
                        onTap: _saving ? null : _pickDate,
                        child: InputDecorator(
                          decoration: InputDecoration(
                            labelText: 'Date (optional)',
                            suffixIcon: _date == null
                                ? const Icon(Icons.calendar_today)
                                : IconButton(
                                    tooltip: 'Clear date',
                                    onPressed: () =>
                                        setState(() => _date = null),
                                    icon: const Icon(Icons.clear),
                                  ),
                          ),
                          child: Text(
                            _date == null
                                ? 'Tap to choose'
                                : DateFormat('d MMMM yyyy')
                                      .format(parseLocalDate(_date!)),
                          ),
                        ),
                      ),
                      const SizedBox(height: 16),
                      TextFormField(
                        key: const ValueKey('claimTime'),
                        controller: _time,
                        enabled: !_saving,
                        keyboardType: TextInputType.datetime,
                        decoration: const InputDecoration(
                          labelText: 'Finish time (optional)',
                          hintText: 'h:mm:ss or mm:ss',
                        ),
                        validator: (v) =>
                            v != null &&
                                v.trim().isNotEmpty &&
                                parseFinishTime(v) == null
                            ? 'Use h:mm:ss or mm:ss, e.g. 4:05:30'
                            : null,
                      ),
                      const SizedBox(height: 8),
                      TextFormField(
                        key: const ValueKey('claimUrl'),
                        controller: _url,
                        enabled: !_saving,
                        keyboardType: TextInputType.url,
                        decoration: const InputDecoration(
                          labelText: 'Results link (optional)',
                          hintText: 'https://',
                        ),
                        validator: (v) {
                          final t = v?.trim() ?? '';
                          if (t.isEmpty) return null;
                          final uri = Uri.tryParse(t);
                          return uri != null &&
                                  (uri.scheme == 'http' ||
                                      uri.scheme == 'https') &&
                                  uri.host.isNotEmpty
                              ? null
                              : 'Paste the full link, starting https://';
                        },
                      ),
                      const SizedBox(height: 8),
                      TextFormField(
                        key: const ValueKey('claimNotes'),
                        controller: _notes,
                        enabled: !_saving,
                        maxLength: 1000,
                        minLines: 2,
                        maxLines: 5,
                        textCapitalization: TextCapitalization.sentences,
                        decoration: const InputDecoration(
                          labelText: 'Notes (optional)',
                          helperText: 'Only you see these.',
                        ),
                      ),
                      if (extras.isNotEmpty) ...[
                        const SizedBox(height: 8),
                        Text(
                          'This also counts as (optional)',
                          style: theme.textTheme.titleSmall,
                        ),
                        const SizedBox(height: 4),
                        Wrap(
                          spacing: 8,
                          runSpacing: 4,
                          children: [
                            for (final d in extras)
                              FilterChip(
                                key: ValueKey('also-${d.code}'),
                                label: Text(d.name),
                                selected: _also.contains(d.id),
                                onSelected: _saving
                                    ? null
                                    : (on) => setState(
                                        () => on
                                            ? _also.add(d.id)
                                            : _also.remove(d.id),
                                      ),
                              ),
                          ],
                        ),
                      ],
                    ],
                    if (_error != null)
                      Padding(
                        padding: const EdgeInsets.only(top: 12),
                        child: Text(
                          _error!,
                          style: TextStyle(color: theme.colorScheme.error),
                        ),
                      ),
                    const SizedBox(height: 20),
                    FilledButton(
                      key: const ValueKey('claimSubmit'),
                      style: FilledButton.styleFrom(
                        minimumSize: const Size(0, 48),
                      ),
                      onPressed: primary == null || _saving
                          ? null
                          : () => _submit(defs),
                      child: _saving
                          ? const SizedBox(
                              width: 20,
                              height: 20,
                              child: CircularProgressIndicator(strokeWidth: 2),
                            )
                          : Text(
                              _also.isEmpty
                                  ? 'Add achievement'
                                  : 'Add ${_also.length + 1} achievements',
                            ),
                    ),
                  ],
                ),
              ),
      ),
    );
  }
}
