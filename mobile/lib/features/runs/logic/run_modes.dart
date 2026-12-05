/// Helpers for a run's `groupMode` (a plain string from the server).
///
/// Modes: `paced`, `single`, `open`, `routes` (Phases 1-5) and `events`,
/// `race` (Phase 8, D76). Keeping the checks here means a screen asks a
/// question ("does this run use pace groups?") instead of comparing strings,
/// a bit like a small `selectors.ts` module in a React app.
library;

/// A day on which people go to different events (e.g. a Saturday parkrun
/// series). Its groups are the individual events.
bool isEventsMode(String mode) => mode == 'events';

/// A one-off race: exactly one event, created with the run.
bool isRaceMode(String mode) => mode == 'race';

/// Either of the two event modes: no pace, leaders or coverage (D79).
bool isEventLikeMode(String mode) => isEventsMode(mode) || isRaceMode(mode);

/// Whether the run is organised into pace groups with leaders: `paced`,
/// `single` and `open`. False for `routes` (the coordinator sets routes) and
/// for `events`/`race`, so pace notes, the pick-a-group prompt, coverage and
/// the leader roster all stay off for them.
bool usesPaceGroups(String mode) =>
    mode != 'routes' && mode != 'everyone' && !isEventLikeMode(mode);

/// A run with no pace groups or leaders (D140), e.g. track night or the Mug
/// Run: whoever is coming joins its one shared group, which holds the chat.
bool isEveryoneMode(String mode) => mode == 'everyone';

/// The modes a weekly series can have. Races are one-off, so the server
/// rejects a `race` series.
const seriesGroupModes = [
  'paced',
  'single',
  'open',
  'routes',
  'events',
  'everyone',
];

/// The modes an ad-hoc run can have.
const adHocGroupModes = [
  'paced',
  'single',
  'open',
  'routes',
  'events',
  'race',
  'everyone',
];

/// The modes offered when changing a run's format after creation (D158):
/// every ad-hoc mode except `race`, which the server never allows a run to
/// move to or from once set. A run already in `race` keeps a fixed, unpickable
/// format instead of showing this list.
const editableGroupModes = [
  'paced',
  'single',
  'open',
  'routes',
  'events',
  'everyone',
];

/// Whether the committee's target spread of paces (8:00 to 12:00/mi plus
/// jog/walk, no big gaps, D128) applies: `paced` runs only. A `single` or `open`
/// run has no spread to fill, so coverage just lists its groups.
bool usesSpreadTarget(String mode) => mode == 'paced';
