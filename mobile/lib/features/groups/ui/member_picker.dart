import 'package:flutter/material.dart';

import '../data/member_dtos.dart';
import 'member_search.dart';

/// The result of [showMemberPicker]: a member, or null for "none". A dismissed
/// sheet returns null from the future itself (no [MemberPick]).
class MemberPick {
  const MemberPick(this.member, {this.unregistered});

  final MemberItem? member;

  /// Set instead of [member] when a member who has not registered in the app
  /// yet was picked (only with `includeUnregistered`).
  final UnregisteredMember? unregistered;
}

/// A bottom sheet with a search field over the club's members. With
/// [noneLabel] an extra first row (e.g. "No coordinator") returns a
/// [MemberPick] with no member. With [includeUnregistered] the search also
/// lists members who have never linked (no member row yet).
Future<MemberPick?> showMemberPicker(
  BuildContext context, {
  required String title,
  String? noneLabel,
  bool includeUnregistered = false,
  Duration debounce = const Duration(milliseconds: 300),
}) => showModalBottomSheet<MemberPick>(
  context: context,
  isScrollControlled: true,
  showDragHandle: true,
  builder: (sheet) => SafeArea(
    child: Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(sheet).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(sheet).height * 0.7,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: Text(title, style: Theme.of(sheet).textTheme.titleLarge),
            ),
            if (noneLabel != null)
              ListTile(
                leading: const Icon(Icons.person_off_outlined),
                title: Text(noneLabel),
                onTap: () => Navigator.of(sheet).pop(const MemberPick(null)),
              ),
            Expanded(
              child: MemberSearchList(
                debounce: debounce,
                onSelect: (m) => Navigator.of(sheet).pop(MemberPick(m)),
                onSelectUnregistered: includeUnregistered
                    ? (u) =>
                          Navigator.of(sheet)
                              .pop(MemberPick(null, unregistered: u))
                    : null,
              ),
            ),
          ],
        ),
      ),
    ),
  ),
);
