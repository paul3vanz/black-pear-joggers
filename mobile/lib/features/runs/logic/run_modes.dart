/// Helpers for a run's `groupMode` (a plain string from the server).
///
/// Modes: `paced`, `single`, `open`, `routes` (Phases 1-5), `events`, `race`
/// (Phase 8, D76) and `social` (D159, ad-hoc only, not really "a run" at
/// all). Keeping the checks here means a screen asks a question ("does this
/// run use pace groups?") instead of comparing strings, a bit like a small
/// `selectors.ts` module in a React app.
library;

/// A day on which people go to different events (e.g. a Saturday parkrun
/// series). Its groups are the individual events.
bool isEventsMode(String mode) => mode == 'events';

/// A one-off race: exactly one event, created with the run.
bool isRaceMode(String mode) => mode == 'race';

/// Either of the two event modes: no pace, leaders or coverage (D79).
bool isEventLikeMode(String mode) => isEventsMode(mode) || isRaceMode(mode);

/// A one-off social gathering with nothing to run (D159), e.g. a chip night
/// or the Christmas party: behaves exactly like [isEveryoneMode], it's just
/// given its own label and explainer, since "everyone runs at their own
/// pace" is the wrong sentence for a get-together with no running in it.
bool isSocialMode(String mode) => mode == 'social';

/// Whether the run is organised into pace groups with leaders: `paced`,
/// `single` and `open`. False for `routes` (the coordinator sets routes) and
/// for `events`/`race`/`everyone`/`social`, so pace notes, the pick-a-group
/// prompt, coverage and the leader roster all stay off for them.
bool usesPaceGroups(String mode) =>
    mode != 'routes' && !isEveryoneMode(mode) && !isEventLikeMode(mode);

/// A run with no pace groups or leaders (D140), e.g. track night or the Mug
/// Run: whoever is coming joins its one shared group, which holds the chat.
/// Also true for [isSocialMode] (D159): server-side the two are the same
/// mechanism (`ClubSession::isEveryoneMode`), just with different copy.
bool isEveryoneMode(String mode) => mode == 'everyone' || isSocialMode(mode);

/// The modes a weekly series can have. Races and social events are one-off,
/// so the server rejects either as a series.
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
  'social',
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
  'social',
];

/// Whether the committee's target spread of paces (8:00 to 12:00/mi plus
/// jog/walk, no big gaps, D128) applies: `paced` runs only. A `single` or
/// `open` run has no spread to fill, so coverage just lists its groups.
bool usesSpreadTarget(String mode) => mode == 'paced';

/// Whether it's worth asking a member's own pace on "I'm coming" (D159): any
/// pace-group mode, or `everyone` (still a run, just with no formal groups).
/// Not `social`: a chip night or the Christmas party has no pace to give.
bool showsOwnPace(String mode) => usesPaceGroups(mode) || mode == 'everyone';
