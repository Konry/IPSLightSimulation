# IPSLightSimulation - design

Status: approved by JP (2026-12-05), incl. the constant-speed ramp rule below.

## Intent
A light that never flashes. One IP-Symcon instance per location (e.g. chicken coop) drives
a Shelly RGBWW through scheduled brightness levels with slow ramps, plus manual and boost
actions that ramp as well.

## Goals
- Schedule with brightness levels; the light ramps between entries. Each entry is a fixed time or
  sunrise/sunset with an offset in minutes (e.g. sunset -15, sunset +120).
- Two ramp speeds: slow (default 30 min) and fast (default 10 min).
- Three mutually exclusive switches (usable from Alexa): light 30 min, light 10 min, boost.
  Every on/off ramps instead of switching hard.
- Boost to a higher level (e.g. 100 %) for night visits, then automatic return.
- Colour and white channel configurable per instance; brightness is separate.
- Works with any Shelly model: only Symcon variables are used.

## Non-goals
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
- Schedule table: type (fixed/sunrise/sunset), time (HH:MM, fixed only), offset in minutes (sun only,
  -720..720), level (0-100 %), ramp (fast/slow).
- Settings: slow ramp minutes (30), fast ramp minutes (10), boost level, boost ramp (1 min), boost duration (min), step interval (s).

**Instance variables**
- Switches: Light slow, Light fast, Boost (mutually exclusive: switching one on sets the others off).
- Target level (slider 0-100 %, default 80 %, usable from Alexa): the level Light slow / Light fast ramp
  to. Changing it while one of them is on ramps to the new level with that ramp (the manual period is
  not extended); otherwise it is only stored. Boost always uses the boost level.
- Status (read-only): Level (%), Mode (Auto, Manual, Boost).

**Ramp rule (all ramps)**
- The ramp duration D is the time for the full path, at constant speed.
  Going up, the full path is 0 to the target; going down, it is 0 to the start level.
  Speed = full path / D. A ramp that starts part way only drives the remaining distance.
- Example: D = 10 min, target 80 %, light already at 30 %: 30/80 of the path is done, the
  remaining 50 points take 6.25 min. 80 % to 0 % takes 10 min.
- Ramps are never restarted from the beginning; a new command continues from the actual level.

**Behaviour**
- The scheduled level is a pure function of the time of day: from an entry's time the level
  moves from the previous entry's level to the entry's level by the ramp rule, then holds.
  Therefore a restart continues the ramp at the right position.
- A ramp duration is clamped to the gap to the next entry (validated in the form).
- Sun times come from the Location control (variables Sunrise and Sunset). They hold the NEXT
  occurrence and jump to tomorrow when the event happens, so the module reads them once per day
  (first read after midnight) and keeps today's value. After a restart in the evening the time of
  day of the variable is used as is (about a minute off). Entries are resolved to times of day each
  tick, wrapped into one day; two entries at the same time: the later row wins. Without a Location
  control sun rows are ignored (status 203, logged once).
- Modes: Auto (schedule), Manual, Boost. Exactly one is active.
- Light slow / Light fast on: ramp to the Target level with the slow
  (30 min) or fast (10 min) ramp. Off: ramp to 0 % with the same ramp. Manual holds until the
  next schedule entry, then Auto resumes and all switches show off.
- Boost on: ramp to the boost level with its own boost ramp (default 1 min, JP: boost must be
  quick). Boost off or after its duration: ramp back to the schedule level (Auto) with the fast ramp.
- Switching from one switch to another continues from the actual level with the new ramp.
- Manual and boost ramps start from the current actual level.

## Constraints
- Everything English, no umlauts; plain classic form layout; vendor "JP".
- Always bump the build in library.json.
- No internal data (IDs, hosts, mail addresses) in the repo.
- Tests run locally only; the ramp logic is a plain PHP class without Symcon dependencies.

## Left to the builder
- Whether the Shelly gain also scales the white channel (verify on the device, only with
  permission); if not, the white level is scaled by the module.
- Exact names, GUIDs, form layout.
