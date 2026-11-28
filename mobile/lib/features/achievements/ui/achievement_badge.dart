import 'package:flutter/material.dart';
import 'package:flutter_svg/flutter_svg.dart';

import '../../../app/theme.dart';

/// BPJ orange for badges: the club orange, Pantone 1575 C (D149).
const badgeOrange = BpjColors.orange;

/// Glyphs shipped in `assets/badges/glyph_<key>.svg`. A definition naming any
/// other key (added on the server before an app update) draws its category's
/// glyph instead, so new achievements never need a release to appear.
const badgeGlyphs = {
  'shoe',
  'calendar',
  'road',
  'star',
  'stopwatch',
  'mountain',
  'xc',
  'track',
  'globe',
  'pin',
  'flag',
  'hands',
  'heart',
  'people',
};

const _categoryGlyph = {
  'participation': 'shoe',
  'distance': 'road',
  'exploration': 'globe',
  'contribution': 'people',
};

String badgeFrameAsset(String category) =>
    'assets/badges/frame_${_categoryGlyph.containsKey(category) ? category : 'participation'}.svg';

String badgeGlyphAsset(String category, String badge) {
  final key = badgeGlyphs.contains(badge)
      ? badge
      : _categoryGlyph[category] ?? 'shoe';
  return 'assets/badges/glyph_$key.svg';
}

/// One badge: the category's frame (medal, hexagon, shield, rosette), the
/// achievement's glyph and an optional level ribbon ("10", "26.2"). Not yet
/// earned badges are drawn grey and faded with a padlock, so the collection
/// reads at a glance. Scales to any [size]; everything is vector.
class AchievementBadge extends StatelessWidget {
  const AchievementBadge({
    super.key,
    required this.category,
    required this.badge,
    this.level,
    this.earned = true,
    this.size = 72,
    this.semanticLabel,
  });

  final String category;
  final String badge;
  final String? level;
  final bool earned;
  final double size;

  /// Read by screen readers; null when a label is shown next to the badge.
  final String? semanticLabel;

  /// Desaturates the artwork (luminance-weighted grey).
  static const _grey = ColorFilter.matrix([
    0.2126, 0.7152, 0.0722, 0, 0, //
    0.2126, 0.7152, 0.0722, 0, 0, //
    0.2126, 0.7152, 0.0722, 0, 0, //
    0, 0, 0, 1, 0, //
  ]);

  @override
  Widget build(BuildContext context) {
    final glyph = size * 0.44;
    Widget art = Stack(
      alignment: Alignment.center,
      clipBehavior: Clip.none,
      children: [
        SvgPicture.asset(
          badgeFrameAsset(category),
          width: size,
          height: size,
          excludeFromSemantics: true,
        ),
        Positioned(
          top: size * (level == null ? 0.28 : 0.22),
          child: SvgPicture.asset(
            badgeGlyphAsset(category, badge),
            width: glyph,
            height: glyph,
            excludeFromSemantics: true,
          ),
        ),
        if (level != null)
          Positioned(
            bottom: size * 0.12,
            child: _Ribbon(text: level!, size: size),
          ),
      ],
    );
    if (!earned) {
      art = Opacity(
        opacity: 0.38,
        child: ColorFiltered(colorFilter: _grey, child: art),
      );
    }
    return Semantics(
      label: semanticLabel,
      image: semanticLabel != null,
      excludeSemantics: true,
      child: SizedBox(
        width: size,
        height: size,
        child: Stack(
          alignment: Alignment.center,
          children: [
            art,
            if (!earned)
              Positioned(
                right: 0,
                bottom: 0,
                child: Container(
                  padding: EdgeInsets.all(size * 0.04),
                  decoration: BoxDecoration(
                    color: Theme.of(context).colorScheme.surface,
                    shape: BoxShape.circle,
                  ),
                  child: Icon(
                    Icons.lock_outline,
                    size: size * 0.2,
                    color: Theme.of(context).colorScheme.onSurfaceVariant,
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class _Ribbon extends StatelessWidget {
  const _Ribbon({required this.text, required this.size});

  final String text;
  final double size;

  @override
  Widget build(BuildContext context) => Container(
    constraints: BoxConstraints(minWidth: size * 0.34, maxWidth: size * 0.7),
    padding: EdgeInsets.symmetric(
      horizontal: size * 0.06,
      vertical: size * 0.015,
    ),
    decoration: BoxDecoration(
      color: badgeOrange,
      borderRadius: BorderRadius.circular(size),
      border: Border.all(color: Colors.white, width: size * 0.02),
    ),
    child: FittedBox(
      fit: BoxFit.scaleDown,
      child: Text(
        text,
        textAlign: TextAlign.center,
        maxLines: 1,
        // The badge has its own colours in light and dark themes.
        style: TextStyle(
          color: Colors.white,
          fontWeight: FontWeight.w800,
          fontSize: size * 0.13,
          height: 1.1,
          letterSpacing: 0.3,
        ),
      ),
    ),
  );
}
