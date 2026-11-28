import 'package:drift/drift.dart';

import '../../../core/db/app_database.dart';

// Shapes from "Achievements, check-ins and thanks" in docs/api-contract.md.
// Hand-written like the other DTOs that map straight to Drift companions.

String? _str(Object? v) => v is String && v.isNotEmpty ? v : null;
int? _int(Object? v) => v is num ? v.toInt() : null;
DateTime? _date(Object? v) => v is String ? DateTime.tryParse(v) : null;

/// The four badge families (D147). Unknown categories draw as participation.
const achievementCategories = [
  'participation',
  'distance',
  'exploration',
  'contribution',
];

String categoryLabel(String category) => switch (category) {
  'participation' => 'Club runs',
  'distance' => 'Running milestones',
  'exploration' => 'Experience and exploration',
  'contribution' => 'Club contribution',
  _ => 'Other',
};

AchievementDefsCompanion achievementDefFromJson(
  Map<String, Object?> json,
  int clubId,
) => AchievementDefsCompanion.insert(
  id: json['id']! as String,
  clubId: clubId,
  code: json['code'] as String? ?? '',
  name: json['name'] as String? ?? '',
  description: json['description'] as String? ?? '',
  category: json['category'] as String? ?? 'participation',
  badge: json['badge'] as String? ?? '',
  level: Value(_str(json['level'])),
  rule: json['rule'] as String? ?? 'claim',
  target: Value(_int(json['count'])),
  claimable: json['claimable'] as bool? ?? false,
  repeat: json['repeat'] as String? ?? 'once',
  requires: Value(
    [for (final r in (json['requires'] as List<Object?>? ?? const [])) '$r']
        .join(','),
  ),
  sortOrder: _int(json['sortOrder']) ?? 0,
  active: json['active'] as bool? ?? true,
);

/// A member's award as the server sends it. Own rows carry the private
/// fields; another member's collection does not.
class EarnedDto {
  const EarnedDto({
    required this.id,
    required this.achievementId,
    required this.source,
    required this.earnedAt,
    this.code,
    this.period,
    this.eventName,
    this.eventDate,
    this.finishTimeS,
    this.resultsUrl,
    this.notes,
    this.celebratedAt,
    this.deletedAt,
  });

  final String id;
  final String achievementId;
  final String? code;
  final String source;
  final DateTime earnedAt;
  final String? period;
  final String? eventName;
  final String? eventDate;
  final int? finishTimeS;
  final String? resultsUrl;
  final String? notes;
  final DateTime? celebratedAt;
  final DateTime? deletedAt;

  bool get isDeleted => deletedAt != null;

  factory EarnedDto.fromJson(Map<String, Object?> json) => EarnedDto(
    id: json['id']! as String,
    achievementId: json['achievementId'] as String? ?? '',
    code: _str(json['code']),
    source: json['source'] as String? ?? 'app',
    earnedAt: _date(json['earnedAt']) ?? DateTime.now(),
    period: _str(json['period']),
    eventName: _str(json['eventName']),
    eventDate: _str(json['eventDate']),
    finishTimeS: _int(json['finishTimeS']),
    resultsUrl: _str(json['resultsUrl']),
    notes: _str(json['notes']),
    celebratedAt: _date(json['celebratedAt']),
    deletedAt: _date(json['deletedAt']),
  );

  Map<String, Object?> toJson() => {
    'id': id,
    'achievementId': achievementId,
    'code': code,
    'source': source,
    'earnedAt': earnedAt.toIso8601String(),
    'period': period,
    'eventName': eventName,
    'eventDate': eventDate,
    'finishTimeS': finishTimeS,
    'resultsUrl': resultsUrl,
  };

  /// [keepCelebration] keeps a local "shown" mark the server hasn't heard yet.
  MyAchievementsCompanion toCompanion(int clubId) =>
      MyAchievementsCompanion.insert(
        id: id,
        clubId: clubId,
        achievementId: achievementId,
        source: source,
        earnedAt: earnedAt,
        period: Value(period),
        eventName: Value(eventName),
        eventDate: Value(eventDate),
        finishTimeS: Value(finishTimeS),
        resultsUrl: Value(resultsUrl),
        notes: Value(notes),
        celebratedAt: Value(celebratedAt),
      );

  /// The same award as a row, for screens that show another member's badges
  /// with the widgets built for one's own.
  MyAchievement toRow(int clubId) => MyAchievement(
    id: id,
    clubId: clubId,
    achievementId: achievementId,
    source: source,
    earnedAt: earnedAt,
    period: period,
    eventName: eventName,
    eventDate: eventDate,
    finishTimeS: finishTimeS,
    resultsUrl: resultsUrl,
    notes: notes,
    celebratedAt: celebratedAt,
    celebrationSynced: true,
  );
}

/// Progress counts behind the badges (`stats` in the contract).
class AchievementStats {
  const AchievementStats({
    this.sessionsAttended = 0,
    this.sessionsThisYear = 0,
    this.sessionsLed = 0,
    this.thanksReceived = 0,
  });

  final int sessionsAttended;
  final int sessionsThisYear;
  final int sessionsLed;
  final int thanksReceived;

  factory AchievementStats.fromJson(Map<String, Object?>? json) =>
      AchievementStats(
        sessionsAttended: _int(json?['sessionsAttended']) ?? 0,
        sessionsThisYear: _int(json?['sessionsThisYear']) ?? 0,
        sessionsLed: _int(json?['sessionsLed']) ?? 0,
        thanksReceived: _int(json?['thanksReceived']) ?? 0,
      );

  Map<String, Object?> toJson() => {
    'sessionsAttended': sessionsAttended,
    'sessionsThisYear': sessionsThisYear,
    'sessionsLed': sessionsLed,
    'thanksReceived': thanksReceived,
  };
}

/// Another member's collection (GET members/{id}/achievements).
class MemberCollection {
  const MemberCollection({required this.items, required this.stats});

  final List<EarnedDto> items;
  final AchievementStats stats;

  factory MemberCollection.fromJson(Map<String, Object?> json) =>
      MemberCollection(
        items: [
          for (final i in (json['items'] as List<Object?>? ?? const []))
            if (i is Map) EarnedDto.fromJson(Map<String, Object?>.from(i)),
        ],
        stats: AchievementStats.fromJson(
          json['stats'] is Map
              ? Map<String, Object?>.from(json['stats']! as Map)
              : null,
        ),
      );

  Map<String, Object?> toJson() => {
    'items': [for (final i in items) i.toJson()],
    'stats': stats.toJson(),
  };
}

/// A thank-you the caller received for leading (GET thanks).
class ReceivedThanks {
  const ReceivedThanks({
    required this.id,
    required this.fromName,
    this.fromMemberId,
    this.sessionId,
    this.sessionTitle,
    this.sessionDate,
    this.message,
    this.createdAt,
  });

  final String id;
  final String fromName;
  final String? fromMemberId;
  final String? sessionId;
  final String? sessionTitle;
  final String? sessionDate;
  final String? message;
  final DateTime? createdAt;

  factory ReceivedThanks.fromJson(Map<String, Object?> json) => ReceivedThanks(
    id: json['id'] as String? ?? '',
    fromName: json['fromName'] as String? ?? 'Member',
    fromMemberId: _str(json['fromMemberId']),
    sessionId: _str(json['sessionId']),
    sessionTitle: _str(json['sessionTitle']),
    sessionDate: _str(json['sessionDate']),
    message: _str(json['message']),
    createdAt: _date(json['createdAt']),
  );
}

/// `h:mm:ss` or `m:ss` for a finish time.
String formatFinishTime(int seconds) {
  final h = seconds ~/ 3600;
  final m = (seconds % 3600) ~/ 60;
  final s = seconds % 60;
  final ss = s.toString().padLeft(2, '0');
  return h > 0 ? '$h:${m.toString().padLeft(2, '0')}:$ss' : '$m:$ss';
}

/// Parses `h:mm:ss`, `mm:ss` or plain minutes into seconds; null when it
/// isn't a time.
int? parseFinishTime(String text) {
  final t = text.trim();
  if (t.isEmpty) return null;
  final parts = t.split(':');
  if (parts.length > 3 || parts.any((p) => int.tryParse(p) == null)) {
    return null;
  }
  final n = [for (final p in parts) int.parse(p)];
  if (n.any((v) => v < 0)) return null;
  final seconds = switch (n.length) {
    1 => n[0] * 60,
    2 => n[0] * 60 + n[1],
    _ => n[0] * 3600 + n[1] * 60 + n[2],
  };
  if (n.length >= 2 && n.last > 59) return null;
  if (n.length == 3 && n[1] > 59) return null;
  return seconds > 0 ? seconds : null;
}
