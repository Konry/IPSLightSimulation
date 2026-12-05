# IPSLightSimulation - design

Status: proposed, awaiting approval.

## Intent
A light that never flashes. One IP-Symcon instance per location (e.g. chicken coop) drives
a Shelly RGBWW through scheduled brightness levels with slow ramps, plus manual and boost
actions that ramp as well.

## Goals
- Schedule of own times with brightness levels; the light ramps between entries.
- Two selectable ramp speeds: fast (default 10 min) and slow (default 30 min).
- Manual light on/off ramps instead of switching hard.
- Boost to a higher level (e.g. 100 %) for night visits, then automatic return.
- Colour and white channel configurable per instance; brightness is separate.
- Works with any Shelly model: only Symcon variables are used.

## Non-goals
- No sun times (own times only, may come later).
- No direct network access to the device.
- No Alexa/gate logic.

## Anti-goals
- The light must never jump (also not after a Symcon restart).
- A boost must never leave the light on forever.
- No error spam: configuration problems are reported once, not on every tick.

## Approaches
1. **Ramp in Symcon with a timer (chosen).** Module writes the dim variable in small steps
   (default every 10 s). Same behaviour on every model; testable without a device.
2. Device-side transitions. Limited duration and model specific; rejected.
3. Symcon events plus scripts. Not reusable, hard to test; rejected.

## Design
**Instance configuration**
- Dim variable (required): the variable that is ramped (Gain or Brightness); mapped from
  0-100 % to the range of its profile.
- Switch variable (optional): set off at 0 %, on above 0 %.
- Colour variable (optional) with colour value; white variable (optional) with white level.
  Both are written when the light turns on.
- Schedule table: time (HH:MM), level (0-100 %), ramp (fast/slow).
- Settings: fast ramp minutes, slow ramp minutes, boost level, boost duration (min), step interval (s).

**Instance variables**
- Light (switch), Boost (switch), Ramp (fast/slow), Level (read-only status).

**Behaviour**
- The scheduled level is a pure function of the time of day: from an entry's time the level
  moves from the previous level to the entry's level over its ramp duration, then holds.
  Therefore a restart continues the ramp at the right position.
- A ramp is clamped to the gap to the next entry (validated in the form).
- Priority: Boost, then manual Light, then schedule.
- Manual Light holds until the next schedule entry. Boost returns to the underlying state
  after its duration or when switched off.
- Manual and boost ramps start from the current actual level and use the selected ramp.

## Constraints
- Everything English, no umlauts; plain classic form layout; vendor "JP".
- Always bump the build in library.json.
- No internal data (IDs, hosts, mail addresses) in the repo.
- Tests run locally only; the ramp logic is a plain PHP class without Symcon dependencies.

## Left to the builder
- Whether the Shelly gain also scales the white channel (verify on the device, only with
  permission); if not, the white level is scaled by the module.
- Exact names, GUIDs, form layout.
