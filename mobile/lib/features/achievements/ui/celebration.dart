import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/db/app_database.dart';
import '../../membership/ui/membership_providers.dart';
import '../data/achievements_repository.dart';
import 'achievement_badge.dart';
import 'achievements_providers.dart';

/// The congratulation line under a badge's name.
String congratulation(AchievementDef def) {
  final n = def.target;
  return switch (def.rule) {
    'attended_sessions' when n == 1 =>
      'Your first BPJ club run is in the bag. Welcome!',
    'attended_sessions' => "You've completed $n BPJ club runs!",
    'attended_sessions_year' => "That's $n club runs this year!",
    'led_sessions' when n == 1 => 'Thank you for leading your first group!',
    'led_sessions' => "You've led $n club runs. Thank you!",
    _ => 'Congratulations on your ${def.name.toLowerCase()}!',
  };
}

const _cheers = ['Brilliant!', 'Nice one!', 'Fantastic!', 'Well done!'];

/// Shows a pop-up for every award not yet celebrated (D148), one at a time,
/// or one summary when several arrive together (e.g. a new phone). Marking
/// them celebrated locally first means the pop-up never repeats here, even
/// offline; the server is told so other devices skip it too.
///
/// Waits while [celebrationPauseProvider] is held (the thank-your-leader
/// sheet), and until the catalogue has the badge's definition.
class CelebrationHost extends ConsumerStatefulWidget {
  const CelebrationHost({super.key, required this.child});

  final Widget child;

  /// More than this many at once get one summary instead of a queue of pop-ups.
  static const summaryFrom = 3;

  @override
  ConsumerState<CelebrationHost> createState() => _CelebrationHostState();
}

class _CelebrationHostState extends ConsumerState<CelebrationHost> {
  bool _showing = false;

  void _schedule() => WidgetsBinding.instance.addPostFrameCallback(
    (_) => unawaited(_maybeShow()),
  );

  Future<void> _maybeShow() async {
    if (!mounted || _showing) return;
    if (ref.read(celebrationPauseProvider) > 0) return;
    final clubId = ref.read(activeClubIdProvider);
    final pending = ref.read(uncelebratedProvider(clubId)).value ?? const [];
    final defs = {
      for (final d
          in ref.read(achievementDefsProvider(clubId)).value ??
              const <AchievementDef>[])
        d.id: d,
    };
    final ready = [
      for (final a in pending)
        if (defs[a.achievementId] != null) (a, defs[a.achievementId]!),
    ];
    if (ready.isEmpty) return;

    _showing = true;
    final batch = ready.length >= CelebrationHost.summaryFrom
        ? ready
        : [ready.first];
    // Marked first: a crash or a kill mid pop-up must not bring it back.
    await ref.read(achievementsRepositoryProvider).markCelebrated(clubId, [
      for (final (a, _) in batch) a.id,
    ]);
    if (mounted) {
      await showAchievementCelebration(context, [
        for (final (_, d) in batch) d,
      ]);
    }
    _showing = false;
    _schedule(); // the next one, if any
  }

  @override
  void initState() {
    super.initState();
    _schedule();
  }

  @override
  Widget build(BuildContext context) {
    final clubId = ref.watch(activeClubIdProvider);
    ref
      ..listen(uncelebratedProvider(clubId), (_, _) => _schedule())
      ..listen(achievementDefsProvider(clubId), (_, _) => _schedule())
      ..listen(celebrationPauseProvider, (_, _) => _schedule());
    return widget.child;
  }
}

/// The reusable celebration: confetti, the badge popping in, its name, a
/// congratulation and one button. Several [defs] show as a small grid.
Future<void> showAchievementCelebration(
  BuildContext context,
  List<AchievementDef> defs,
) => showGeneralDialog<void>(
  context: context,
  barrierDismissible: true,
  barrierLabel: 'Close',
  barrierColor: Colors.black54,
  transitionDuration: const Duration(milliseconds: 250),
  pageBuilder: (_, _, _) => AchievementCelebration(defs: defs),
  transitionBuilder: (_, animation, _, child) =>
      FadeTransition(opacity: animation, child: child),
);

class AchievementCelebration extends StatefulWidget {
  const AchievementCelebration({super.key, required this.defs});

  final List<AchievementDef> defs;

  @override
  State<AchievementCelebration> createState() => _AchievementCelebrationState();
}

class _AchievementCelebrationState extends State<AchievementCelebration>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 2600),
  );
  late final String _cheer = _cheers[math.Random().nextInt(_cheers.length)];

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    // Reduce motion: no confetti and no bounce, the badge is simply there.
    if (MediaQuery.disableAnimationsOf(context)) {
      _controller.value = 1;
    } else if (!_controller.isAnimating && _controller.value == 0) {
      unawaited(_controller.forward());
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final defs = widget.defs;
    final single = defs.length == 1;
    final pop = CurvedAnimation(
      parent: _controller,
      curve: const Interval(0, 0.35, curve: Curves.elasticOut),
    );
    final title = single
        ? defs.single.name
        : "You've earned ${defs.length} new badges";
    final message = single
        ? congratulation(defs.single)
        : 'Every run is worth celebrating. Find them all in My achievements.';

    return Stack(
      children: [
        if (!MediaQuery.disableAnimationsOf(context))
          Positioned.fill(
            child: IgnorePointer(
              child: AnimatedBuilder(
                animation: _controller,
                builder: (_, _) => CustomPaint(
                  painter: ConfettiPainter(progress: _controller.value),
                ),
              ),
            ),
          ),
        Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Material(
              color: theme.colorScheme.surface,
              borderRadius: BorderRadius.circular(24),
              clipBehavior: Clip.antiAlias,
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 360),
                child: SingleChildScrollView(
                  padding: const EdgeInsets.fromLTRB(24, 28, 24, 16),
                  child: Semantics(
                    liveRegion: true,
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        ScaleTransition(
                          scale: pop,
                          child: single
                              ? AchievementBadge(
                                  category: defs.single.category,
                                  badge: defs.single.badge,
                                  level: defs.single.level,
                                  size: 140,
                                )
                              : Wrap(
                                  alignment: WrapAlignment.center,
                                  spacing: 8,
                                  runSpacing: 8,
                                  children: [
                                    for (final d in defs.take(9))
                                      AchievementBadge(
                                        category: d.category,
                                        badge: d.badge,
                                        level: d.level,
                                        size: 64,
                                        semanticLabel: d.name,
                                      ),
                                  ],
                                ),
                        ),
                        const SizedBox(height: 20),
                        Text(
                          _cheer,
                          style: theme.textTheme.titleMedium?.copyWith(
                            color: theme.colorScheme.primary,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          title,
                          textAlign: TextAlign.center,
                          style: theme.textTheme.headlineSmall?.copyWith(
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                        if (single) ...[
                          const SizedBox(height: 8),
                          Text(
                            defs.single.description,
                            textAlign: TextAlign.center,
                            style: theme.textTheme.bodyMedium?.copyWith(
                              color: theme.colorScheme.onSurfaceVariant,
                            ),
                          ),
                        ],
                        const SizedBox(height: 8),
                        Text(
                          message,
                          textAlign: TextAlign.center,
                          style: theme.textTheme.bodyLarge,
                        ),
                        const SizedBox(height: 20),
                        SizedBox(
                          width: double.infinity,
                          child: FilledButton(
                            key: const ValueKey('celebrationClose'),
                            style: FilledButton.styleFrom(
                              minimumSize: const Size(0, 48),
                            ),
                            onPressed: () => Navigator.of(context).pop(),
                            child: const Text('Brilliant, thanks'),
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
      ],
    );
  }
}

/// Paper confetti in club colours falling from the top, drawn from one
/// [progress] value (0 to 1), so it needs no package and no per-frame state.
/// The same seed gives the same pieces on every frame.
class ConfettiPainter extends CustomPainter {
  ConfettiPainter({required this.progress, this.count = 90, this.seed = 7});

  final double progress;
  final int count;
  final int seed;

  static const _colors = [
    badgeOrange,
    Colors.white,
    Color(0xFF171717),
    Color(0xFF737373),
  ];

  @override
  void paint(Canvas canvas, Size size) {
    if (progress <= 0 || progress >= 1) return;
    final random = math.Random(seed);
    final paint = Paint();
    // Fade out over the last fifth.
    final fade = progress > 0.8 ? (1 - progress) / 0.2 : 1.0;
    for (var i = 0; i < count; i++) {
      final startX = random.nextDouble() * size.width;
      final drift = (random.nextDouble() - 0.5) * size.width * 0.3;
      final delay = random.nextDouble() * 0.25;
      final speed = 0.8 + random.nextDouble() * 0.7;
      final spin = (random.nextDouble() - 0.5) * 12;
      final w = 6 + random.nextDouble() * 6;
      final h = 3 + random.nextDouble() * 4;
      final color = _colors[random.nextInt(_colors.length)];
      final t = ((progress - delay) / (1 - delay)).clamp(0.0, 1.0);
      if (t <= 0) continue;
      final x = startX + drift * t + math.sin(t * 10 + i) * 12;
      final y = -20 + (size.height + 40) * t * speed;
      paint.color = color.withValues(alpha: fade);
      canvas
        ..save()
        ..translate(x, y)
        ..rotate(spin * t)
        ..drawRect(
          Rect.fromCenter(center: Offset.zero, width: w, height: h),
          paint,
        )
        ..restore();
    }
  }

  @override
  bool shouldRepaint(ConfettiPainter old) => old.progress != progress;
}
