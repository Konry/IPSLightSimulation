# IPSLightSimulation

IP-Symcon module for a light that never flashes: it ramps a dimmer (e.g. a Shelly RGBW) along a
schedule and ramps for manual switching and boost as well. One instance per location.

## Installation
Module Control: add this repository URL, then create the instance "Light Simulation".

## Setup
- **Dim variable**: the variable that is ramped (gain or brightness of the Shelly). Required.
- **Switch variable**: optional on/off variable, set off at 0 %.
- **Colour / white variable**: optional, written when the light turns on. The white level is scaled with
  the light level if "Scale white" is set.
- **Schedule**: type (fixed time, sunrise or sunset), time (HH:MM, for fixed time) or offset in minutes (for
  sunrise/sunset, e.g. -15 or 120), level (%), ramp (slow/fast). At each time the light ramps to the level
  and holds it until the next entry. 0 % is off. Sunrise and sunset come from the Location control of
  Symcon; without it only fixed rows work.
- **Settings**: slow ramp (30 min), fast ramp (10 min), boost level (100 %),
  boost ramp up (1 min), boost duration (30 min), step interval (10 s).

The module is the only one that should set the dim variable. Do not change it by hand.

## Variables
- **Light slow / Light fast**: on ramps to the **Target level** with the slow (30 min) or fast (10 min) ramp,
  off ramps to 0 % with the same ramp. Holds until the next schedule entry, then the schedule takes over again.
- **Target level**: slider 0-100 % (default 80 %), the level Light slow / Light fast ramp to. Set it first,
  then pick the speed with the switch (e.g. 30 % slowly). Changing it while a Light switch is on ramps to the
  new level with that switch's speed; otherwise the value is only stored.
- **Boost**: ramps up to the boost level quickly (boost ramp, 1 min), returns to the schedule with the fast ramp
  after the boost duration or when switched off.
- The three switches are mutually exclusive and can be used from Alexa.
- **Level** (status), **Mode** (Auto, Manual, Boost).

## Ramp rule
The ramp duration is the time for the full path at constant speed. Going up the full path is 0 to the
target, going down it is 0 to the start level. A ramp that starts part way only drives the remaining
distance: with a 10 min ramp, from 30 % to 80 % takes 6.25 min; from 80 % to 0 % takes 10 min.
After a Symcon restart the light continues from the level the device shows, it never jumps.

## Notes
- Turn-on writes the dim variable first, then the switch variable, colour and white. Check on your
  device that this order works for it.
- Details: [docs/design.md](docs/design.md).
