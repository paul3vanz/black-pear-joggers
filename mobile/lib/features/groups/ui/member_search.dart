import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../membership/ui/membership_providers.dart';
import '../../runs/ui/runs_providers.dart';
import '../../members/ui/member_avatar.dart';
import '../data/member_dtos.dart';
import '../data/members_repository.dart';

/// "Leader", "Committee", "Admin".
String roleLabel(String role) => switch (role) {
  'leader' => 'Leader',
  'committee' => 'Committee',
  'admin' => 'Admin',
  _ => role,
};

/// A search box plus the matching members (committee tools): debounced
/// `MembersRepository.search`, name, an active/lapsed chip and role chips.
/// Shared by the coordinator picker and the members and roles screen. The
/// server returns at most 50, so a long list says to narrow the search.
class MemberSearchList extends ConsumerStatefulWidget {
  const MemberSearchList({
    super.key,
    required this.onSelect,
    this.onSelectUnregistered,
    this.debounce = const Duration(milliseconds: 300),
  });

  final void Function(MemberItem member) onSelect;

  /// When set, a search also lists current members who have never linked (no
  /// member row yet) under their own heading, and tapping one calls this.
  final void Function(UnregisteredMember member)? onSelectUnregistered;
  final Duration debounce;

  @override
  ConsumerState<MemberSearchList> createState() => MemberSearchListState();
}

class MemberSearchListState extends ConsumerState<MemberSearchList> {
  static const pageSize = 50;

  final _controller = TextEditingController();
  Timer? _timer;
  List<MemberItem> _items = const [];
  List<UnregisteredMember> _unregistered = const [];
  Object? _error;
  bool _loading = true;
  int _generation = 0;

  @override
  void initState() {
    super.initState();
    unawaited(_load());
  }

  @override
  void dispose() {
    _timer?.cancel();
    _controller.dispose();
    super.dispose();
  }

  /// Swaps in an updated member (after a role change) without a new search.
  void replace(MemberItem member) {
    setState(() {
      _items = [
        for (final m in _items) m.memberId == member.memberId ? member : m,
      ];
    });
  }

  void _onChanged(String _) {
    _timer?.cancel();
    _timer = Timer(widget.debounce, () => unawaited(_load()));
  }

  Future<void> _load() async {
    final generation = ++_generation;
    final clubId = ref.read(activeClubIdProvider);
    final repo = ref.read(membersRepositoryProvider);
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final q = _controller.text.trim();
      var unregistered = const <UnregisteredMember>[];
      List<MemberItem> items;
      if (widget.onSelectUnregistered != null) {
        final found = await repo.searchWithUnregistered(
          clubId,
          q,
          limit: pageSize,
        );
        items = found.members;
        unregistered = found.unregistered;
      } else {
        items = await repo.search(clubId, q, limit: pageSize);
      }
      if (!mounted || generation != _generation) return;
      setState(() {
        _items = items;
        _unregistered = unregistered;
        _loading = false;
      });
    } on Object catch (e) {
      if (!mounted || generation != _generation) return;
      setState(() {
        _error = e;
        _loading = false;
      });
    }
  }

  /// Members who have not registered in the app yet, under a heading, or a
  /// hint to type a name while there is nothing to search for yet.
  List<Widget> _unregisteredRows(ThemeData theme) {
    if (_unregistered.isEmpty) {
      if (_controller.text.trim().length >= 2) return const [];
      return [
        Padding(
          padding: const EdgeInsets.all(16),
          child: Text(
            "Type a name to also find members who haven't registered in the "
            'app yet.',
            style: theme.textTheme.bodySmall,
          ),
        ),
      ];
    }
    return [
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
        child: Text(
          'Not registered in the app yet',
          style: theme.textTheme.titleSmall,
        ),
      ),
      for (final u in _unregistered)
        ListTile(
          key: ValueKey('athlete-${u.athleteId}'),
          leading: const CircleAvatar(child: Icon(Icons.person_outline)),
          title: Text(u.displayName),
          subtitle: Text(
            u.status == 'active'
                ? 'Not registered in the app'
                : 'Not registered in the app · Lapsed',
          ),
          onTap: () => widget.onSelectUnregistered!(u),
        ),
    ];
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final results = <Widget>[
      if (_loading) const LinearProgressIndicator(),
      if (_error != null)
        Padding(
          padding: const EdgeInsets.all(16),
          child: Row(
            children: [
              Expanded(child: Text(runsErrorMessage(_error!))),
              TextButton(
                onPressed: () => unawaited(_load()),
                child: const Text('Retry'),
              ),
            ],
          ),
        ),
      if (!_loading &&
          _error == null &&
          _items.isEmpty &&
          _unregistered.isEmpty)
        const Padding(
          padding: EdgeInsets.all(16),
          child: Text('No members found.'),
        ),
      for (final m in _items)
        ListTile(
          key: ValueKey(m.memberId),
          // Avatar only: the row's own tap action selects the member (D69).
          leading: MemberAvatar(memberId: m.memberId, name: m.displayName),
          title: Text(m.displayName),
          subtitle: _Chips(member: m),
          onTap: () => widget.onSelect(m),
        ),
      if (_items.length >= pageSize)
        Padding(
          padding: const EdgeInsets.all(16),
          child: Text(
            'Showing the first $pageSize. Type a name to narrow it down.',
            style: theme.textTheme.bodySmall,
          ),
        ),
      if (widget.onSelectUnregistered != null) ..._unregisteredRows(theme),
    ];
    final field = Padding(
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 8),
      child: TextField(
        controller: _controller,
        onChanged: _onChanged,
        textInputAction: TextInputAction.search,
        decoration: const InputDecoration(
          labelText: 'Search members',
          prefixIcon: Icon(Icons.search),
          border: OutlineInputBorder(),
        ),
      ),
    );
    return Column(
      children: [
        field,
        Expanded(child: ListView(children: results)),
      ],
    );
  }
}

class _Chips extends StatelessWidget {
  const _Chips({required this.member});

  final MemberItem member;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Wrap(
      spacing: 6,
      children: [
        Chip(
          visualDensity: VisualDensity.compact,
          label: Text(member.status == 'active' ? 'Active' : 'Lapsed'),
          backgroundColor: member.status == 'active'
              ? scheme.secondaryContainer
              : scheme.errorContainer,
        ),
        if (!member.hasApp)
          const Chip(
            visualDensity: VisualDensity.compact,
            label: Text('Not on the app'),
          ),
        for (final r in member.roles)
          Chip(visualDensity: VisualDensity.compact, label: Text(roleLabel(r))),
      ],
    );
  }
}
