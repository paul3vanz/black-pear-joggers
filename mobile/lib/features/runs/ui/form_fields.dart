import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/db/app_database.dart';
import '../../../core/ui/admin_only.dart';
import '../../../core/util/clock_time.dart';
import '../data/runs_repository.dart';
import '../data/session_changes.dart';
import '../logic/run_modes.dart';
import 'run_format.dart';
import 'runs_providers.dart';
import 'session_actions.dart';

/// A tap-to-pick time field holding an `HH:mm` string (club-local time, no
/// time zone conversion).
class TimeField extends FormField<String> {
  TimeField({
    super.key,
    required String label,
    super.initialValue,
    super.onSaved,
    ValueChanged<String>? onChanged,
  }) : super(
         validator: (v) =>
             (v == null || parseHm(v) == null) ? 'Pick a time' : null,
         builder: (state) {
           Future<void> pick() async {
             final current = parseHm(state.value ?? '') ?? 19 * 60;
             final picked = await showTimePicker(
               context: state.context,
               initialTime: TimeOfDay(
                 hour: current ~/ 60,
                 minute: current % 60,
               ),
             );
             if (picked == null) return;
             final value = formatHm(picked.hour * 60 + picked.minute);
             state.didChange(value);
             onChanged?.call(value);
           }

           return InkWell(
             onTap: pick,
             child: InputDecorator(
               decoration: InputDecoration(
                 labelText: label,
                 border: const OutlineInputBorder(),
                 errorText: state.errorText,
                 suffixIcon: const Icon(Icons.schedule),
               ),
               child: Text(
                 state.value == null ? 'Not set' : formatClock(state.value!),
               ),
             ),
           );
         },
       );
}

/// A tap-to-pick date field holding a `yyyy-MM-dd` string. Optional fields
/// (`required: false`) can be cleared.
class DateField extends FormField<String> {
  DateField({
    super.key,
    required String label,
    super.initialValue,
    bool required = true,
    DateTime? firstDate,
    super.onSaved,
    ValueChanged<String?>? onChanged,
    FormFieldValidator<String>? extraValidator,
  }) : super(
         validator: (v) {
           if (required && (v == null || v.isEmpty)) return 'Pick a date';
           return extraValidator?.call(v);
         },
         builder: (state) {
           Future<void> pick() async {
             final initial = state.value == null || state.value!.isEmpty
                 ? DateTime.now()
                 : parseLocalDate(state.value!);
             final first = firstDate ?? DateTime(2020);
             final picked = await showDatePicker(
               context: state.context,
               initialDate: initial.isBefore(first) ? first : initial,
               firstDate: first.isBefore(initial) ? first : initial,
               lastDate: DateTime(2100),
             );
             if (picked == null) return;
             final value = localDateString(picked);
             state.didChange(value);
             onChanged?.call(value);
           }

           final value = state.value;
           return InkWell(
             onTap: pick,
             child: InputDecorator(
               decoration: InputDecoration(
                 labelText: label,
                 border: const OutlineInputBorder(),
                 errorText: state.errorText,
                 suffixIcon: !required && value != null && value.isNotEmpty
                     ? IconButton(
                         icon: const Icon(Icons.clear),
                         tooltip: 'Clear',
                         onPressed: () {
                           state.didChange(null);
                           onChanged?.call(null);
                         },
                       )
                     : const Icon(Icons.calendar_today),
               ),
               child: Text(
                 value == null || value.isEmpty
                     ? (required ? 'Not set' : 'None')
                     : longDate(value),
               ),
             ),
           );
         },
       );
}

/// The sentinel item value for "+ Add new location" in [VenueDropdown].
/// Never a real venue id (those are UUIDs from the server).
const _addVenueValue = '__add_venue__';

/// Venue dropdown over the cached venues, with a "No venue" choice and an
/// inline "+ Add new location" option (D157): a one-off venue can be added
/// from here without a trip to Manage locations first. Full detail (notes,
/// coordinates) still only lives there; this collects just a name and an
/// optional address.
class VenueDropdown extends ConsumerStatefulWidget {
  const VenueDropdown({
    super.key,
    required this.clubId,
    required this.value,
    required this.onChanged,
  });

  final int clubId;
  final String? value;
  final ValueChanged<String?> onChanged;

  @override
  ConsumerState<VenueDropdown> createState() => _VenueDropdownState();
}

class _VenueDropdownState extends ConsumerState<VenueDropdown> {
  // Lets a newly added venue become the field's displayed value even though
  // DropdownButtonFormField only reads `initialValue` once, on creation.
  final _fieldKey = GlobalKey<FormFieldState<String?>>();

  // Stands in for the write landing in the cached venues list: without it,
  // the dropdown could briefly hold a value with no matching item (an
  // assertion failure) if its own rebuild beats the venues stream's.
  Venue? _justAdded;

  Future<void> _addVenue() async {
    final input = await _askVenue(context);
    if (input == null || !mounted) return;
    final repo = ref.read(runsRepositoryProvider);
    Venue? created;
    final ok = await runWrite(context, ref, () async {
      created = await repo.createVenue(
        widget.clubId,
        name: input.name,
        address: input.address,
      );
      return created;
    }, success: 'Location added');
    final venue = created;
    if (!ok || venue == null || !mounted) return;
    setState(() => _justAdded = venue);
    _fieldKey.currentState?.didChange(venue.id);
    widget.onChanged(venue.id);
  }

  @override
  Widget build(BuildContext context) {
    final clubId = widget.clubId;
    var venues = ref.watch(venuesProvider(clubId)).value ?? const <Venue>[];
    final added = _justAdded;
    if (added != null && venues.every((v) => v.id != added.id)) {
      venues = [...venues, added];
    }
    final known = venues.any((v) => v.id == widget.value);
    return DropdownButtonFormField<String?>(
      key: _fieldKey,
      initialValue: known ? widget.value : null,
      isExpanded: true,
      decoration: const InputDecoration(
        labelText: 'Venue',
        border: OutlineInputBorder(),
      ),
      items: [
        const DropdownMenuItem<String?>(child: Text('No venue')),
        for (final v in venues)
          DropdownMenuItem<String?>(
            value: v.id,
            child: Text(v.name, overflow: TextOverflow.ellipsis),
          ),
        const DropdownMenuItem<String?>(
          value: _addVenueValue,
          child: Text('+ Add new location'),
        ),
      ],
      onChanged: (v) {
        if (v == _addVenueValue) {
          unawaited(_addVenue());
          return;
        }
        widget.onChanged(v);
      },
    );
  }
}

/// Asks for a new venue's name and optional address; returns null if
/// cancelled. Used by [VenueDropdown]'s "+ Add new location" item (D157).
Future<({String name, String? address})?> _askVenue(BuildContext context) {
  final name = TextEditingController();
  final address = TextEditingController();
  return showDialog<({String name, String? address})>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, setState) => AlertDialog(
        title: const Text('Add a location'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            TextField(
              controller: name,
              autofocus: true,
              textCapitalization: TextCapitalization.words,
              decoration: const InputDecoration(
                labelText: 'Name',
                border: OutlineInputBorder(),
              ),
              onChanged: (_) => setState(() {}),
            ),
            formGap,
            TextField(
              controller: address,
              textCapitalization: TextCapitalization.words,
              decoration: const InputDecoration(
                labelText: 'Address (optional)',
                border: OutlineInputBorder(),
              ),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(ctx).pop(),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: name.text.trim().isEmpty
                ? null
                : () => Navigator.of(ctx).pop((
                    name: name.text.trim(),
                    address: address.text.trim().isEmpty
                        ? null
                        : address.text.trim(),
                  )),
            child: const Text('Add'),
          ),
        ],
      ),
    ),
  ).whenComplete(() {
    name.dispose();
    address.dispose();
  });
}

/// Group mode dropdown. [modes] is what to offer: [seriesGroupModes] for a
/// series (no `race`), [adHocGroupModes] for a one-off run.
class GroupModeDropdown extends StatelessWidget {
  const GroupModeDropdown({
    super.key,
    required this.value,
    required this.onChanged,
    this.modes = adHocGroupModes,
  });

  final String value;
  final List<String> modes;
  final ValueChanged<String> onChanged;

  @override
  Widget build(BuildContext context) => DropdownButtonFormField<String>(
    initialValue: value,
    isExpanded: true,
    decoration: InputDecoration(
      labelText: 'How we run',
      helperText: groupModeExplainer(value),
      helperMaxLines: 2,
      border: const OutlineInputBorder(),
    ),
    items: [
      // A current value outside [modes] is kept so the dropdown never asserts.
      for (final m in modes.contains(value) ? modes : [...modes, value])
        DropdownMenuItem(value: m, child: Text(groupModeLabel(m))),
    ],
    onChanged: (v) => onChanged(v ?? value),
  );
}

/// "This run has set routes" switch (D140). Off hides the Routes card, for
/// runs such as the Mug Run or track night that have no route to pick.
class UsesRoutesSwitch extends StatelessWidget {
  const UsesRoutesSwitch({
    super.key,
    required this.value,
    required this.onChanged,
  });

  final bool value;
  final ValueChanged<bool> onChanged;

  @override
  Widget build(BuildContext context) => SwitchListTile(
    key: const ValueKey('uses-routes'),
    contentPadding: EdgeInsets.zero,
    title: const Text('Has set routes'),
    subtitle: const Text(
      'Turn off for runs with no routes to pick, so the Routes box is hidden.',
    ),
    value: value,
    onChanged: onChanged,
  );
}

/// "This run counts towards club-run achievements" switch (D160). Off for
/// things listed as runs that aren't really a club event, e.g. parkrun
/// tourism: a check-in still records, but earns no badge.
class CountsForAchievementsSwitch extends StatelessWidget {
  const CountsForAchievementsSwitch({
    super.key,
    required this.value,
    required this.onChanged,
  });

  final bool value;
  final ValueChanged<bool> onChanged;

  @override
  Widget build(BuildContext context) => SwitchListTile(
    key: const ValueKey('counts-for-achievements'),
    contentPadding: EdgeInsets.zero,
    title: const Text('Counts towards achievements'),
    subtitle: const Text(
      'Turn off for things listed as runs that are not really a club event, '
      'e.g. parkrun tourism. Check-ins still record, just earn no badge.',
    ),
    value: value,
    onChanged: onChanged,
  );
}

/// Optional duration in minutes (the server accepts 15-600). An empty field means
/// "no end time" (D47): the run shows only its start time. The clear button makes
/// that explicit.
class DurationField extends StatelessWidget {
  const DurationField({super.key, required this.controller});

  final TextEditingController controller;

  /// Empty is valid (no end time); otherwise 15 to 600.
  static String? validate(String? v) {
    final text = (v ?? '').trim();
    if (text.isEmpty) return null;
    final n = int.tryParse(text);
    if (n == null || n < 15 || n > 600) {
      return 'Enter 15 to 600 minutes, or clear for no end time';
    }
    return null;
  }

  /// The parsed value, or null for "no end time". Call after [validate] passed.
  static int? parse(TextEditingController c) => int.tryParse(c.text.trim());

  @override
  // ValueListenableBuilder ~ re-render when the controller's text changes
  // (a TextEditingController is a ValueNotifier<TextEditingValue>).
  Widget build(BuildContext context) => ValueListenableBuilder(
    valueListenable: controller,
    builder: (context, value, _) => TextFormField(
      controller: controller,
      keyboardType: TextInputType.number,
      decoration: InputDecoration(
        labelText: 'Duration (minutes)',
        hintText: 'No end time',
        helperText: value.text.trim().isEmpty
            ? 'No end time: only the start time is shown'
            : null,
        border: const OutlineInputBorder(),
        suffixIcon: value.text.isEmpty
            ? null
            : IconButton(
                tooltip: 'No end time',
                icon: const Icon(Icons.clear),
                onPressed: controller.clear,
              ),
      ),
      validator: validate,
    ),
  );
}

/// Shared spacing between form fields.
const formGap = SizedBox(height: 16);

/// The AppBar "Save" action with an in-progress indicator.
Widget saveAction({required bool saving, required VoidCallback onPressed}) =>
    TextButton(
      onPressed: saving ? null : onPressed,
      child: saving
          ? const SizedBox.square(
              dimension: 18,
              child: CircularProgressIndicator(strokeWidth: 2),
            )
          : const Text('Save'),
    );

/// Today as `yyyy-MM-dd` (device clock).
String todayString() => localDateString(DateTime.now());

/// "Coordinator: Jo Bloggs" with a button to change it (committee/admin
/// only). A coordinator can add routes and groups for the run, and for a
/// coached session is its coach, so nobody is asked to lead it (D162).
class CoordinatorTile extends StatelessWidget {
  const CoordinatorTile({
    super.key,
    required this.name,
    required this.onPick,
    this.helperText = 'Can add routes and groups for this run.',
  });

  final String? name;
  final VoidCallback onPick;
  final String helperText;

  @override
  Widget build(BuildContext context) => InputDecorator(
    decoration: InputDecoration(
      labelText: 'Coordinator',
      helperText: helperText,
      helperMaxLines: 3,
      border: const OutlineInputBorder(),
    ),
    child: Row(
      children: [
        Expanded(child: Text(name ?? 'No coordinator')),
        const AdminBadge(),
        TextButton(
          onPressed: onPick,
          child: Text(name == null ? 'Choose' : 'Change'),
        ),
      ],
    ),
  );
}
