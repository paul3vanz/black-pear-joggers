// Payloads for "Achievements, check-ins and thanks" (D143-D148).

Map<String, Object?> defJson(
  String id, {
  String? code,
  String name = 'First club run',
  String category = 'participation',
  String badge = 'shoe',
  String? level,
  String rule = 'attended_sessions',
  int? count,
  bool claimable = false,
  String repeat = 'once',
  List<String> requires = const [],
  int sortOrder = 0,
  bool active = true,
}) => {
  'id': id,
  'code': code ?? id,
  'name': name,
  'description': '$name description',
  'category': category,
  'badge': badge,
  'level': level,
  'rule': rule,
  'count': count,
  'claimable': claimable,
  'repeat': repeat,
  'requires': requires,
  'sortOrder': sortOrder,
  'active': active,
  'updatedAt': '2026-10-01T00:00:00.000Z',
};

Map<String, Object?> earnedJson(
  String id,
  String achievementId, {
  String source = 'app',
  String earnedAt = '2026-10-12T20:00:00.000Z',
  String? eventName,
  int? finishTimeS,
  String? celebratedAt,
  String? deletedAt,
  String? period,
}) => {
  'id': id,
  'achievementId': achievementId,
  'code': achievementId,
  'source': source,
  'earnedAt': earnedAt,
  'period': period,
  'eventName': eventName,
  'eventDate': null,
  'finishTimeS': finishTimeS,
  'resultsUrl': null,
  'notes': null,
  'celebratedAt': celebratedAt,
  'updatedAt': earnedAt,
  'deletedAt': deletedAt,
};

Map<String, Object?> checkInJson(
  String sessionId, {
  bool attended = true,
  String? groupId,
  bool led = false,
  List<String> thanked = const [],
}) => {
  'id': 'ci-$sessionId',
  'sessionId': sessionId,
  'sessionDate': '2026-10-12',
  'attended': attended,
  'groupId': groupId,
  'led': led,
  'source': 'member',
  'confirmedAt': '2026-10-12T20:00:00.000Z',
  'thankedLeaderIds': thanked,
  'updatedAt': '2026-10-12T20:00:00.000Z',
};

Map<String, Object?> statsJson({
  int attended = 0,
  int thisYear = 0,
  int led = 0,
  int thanks = 0,
}) => {
  'sessionsAttended': attended,
  'sessionsThisYear': thisYear,
  'sessionsLed': led,
  'thanksReceived': thanks,
};

Map<String, Object?> mineJson(
  List<Map<String, Object?>> items, {
  Map<String, Object?>? stats,
}) => {
  'items': items,
  'stats': stats ?? statsJson(),
  'serverTime': '2026-10-12T20:00:00.000Z',
};
